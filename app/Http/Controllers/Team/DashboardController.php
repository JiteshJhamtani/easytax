<?php

namespace App\Http\Controllers\Team;

use App\Http\Controllers\Controller;
use App\Models\Application;
use App\Models\Service;
use App\Services\EasyTaxToolBridge;
use App\Services\SessionResolver;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

class DashboardController extends Controller
{
    public function index(Request $request): View
    {
        $sortColumns = [
            'id' => 'applications.id',
            'service' => 'service_name',
            'status' => 'status_text',
            'date' => 'applications.updated_at',
        ];
        $filters = $request->validate([
            'session' => ['nullable', 'string'],
            'search' => ['nullable', 'string', 'max:255'],
            'sort' => ['nullable', Rule::in(array_keys($sortColumns))],
            'direction' => ['nullable', Rule::in(['asc', 'desc'])],
            'per_page' => ['nullable', 'integer', Rule::in([10, 25, 50, 100])],
        ]);
        $sessions = SessionResolver::all();
        $currentSessionLabel = SessionResolver::activeSessionLabel($filters['session'] ?? null);
        $assigned = Application::where('assigned_to', $request->user()->id)->inSession($currentSessionLabel);
        $totals = (clone $assigned)->toBase()
            ->selectRaw('COUNT(*) AS assigned')
            ->selectRaw("COUNT(CASE WHEN status IN ('SUBMITTED', 'PENDING', 'IN_PROGRESS') THEN 1 END) AS active")
            ->selectRaw("COUNT(CASE WHEN status = 'COMPLETED' THEN 1 END) AS completed")
            ->first();

        $sort = $filters['sort'] ?? 'id';
        $direction = $filters['direction'] ?? 'desc';
        $search = trim($filters['search'] ?? '');
        $rows = $assigned->leftJoin((new Service)->getTable().' as services', 'services.id', '=', 'applications.service_id')
            ->select('applications.id', 'applications.updated_at', 'services.name as service_name')
            ->selectRaw('CAST(applications.status AS CHAR) AS status_text');

        foreach (preg_split('/\s+/u', $search, -1, PREG_SPLIT_NO_EMPTY) as $word) {
            $pattern = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $word).'%';
            $rows->whereRaw("CONCAT_WS(' ', CONCAT('#', applications.id), COALESCE(services.name, 'Unknown Service'),
                REPLACE(applications.status, '_', ' '), DATE_FORMAT(applications.updated_at, '%d %b, %Y')) LIKE ? ESCAPE '!'", [$pattern]);
        }

        $rows->orderBy($sortColumns[$sort], $direction);
        if ($sort !== 'id') {
            $rows->orderByDesc('applications.id');
        }
        $applications = $rows->paginate((int) ($filters['per_page'] ?? 10), total: $search === '' ? (int) $totals->assigned : null)
            ->withQueryString();

        return view('team.dashboard', compact('applications', 'totals', 'sessions', 'currentSessionLabel', 'search', 'sort', 'direction'));
    }

    // 2. The Detailed View Page (Privacy Enforced!)
    public function show($id)
    {
        // Security Check: Ensure they can only view apps assigned to them
        $application = Application::with('service')
            ->where('id', $id)
            ->where('assigned_to', Auth::id())
            ->firstOrFail();

        return view('team.applications.show', compact('application'));
    }

    // 3. Update Status (Now handles pending_reason AND sends emails!)
    public function updateStatus(Request $request, $id)
    {
        // Force the status to uppercase BEFORE validation runs so it doesn't get rejected!
        if ($request->has('status')) {
            $request->merge(['status' => strtoupper($request->status)]);
        }

        $request->validate([
            'status' => 'required|string|in:IN_PROGRESS,E_FILING,OTP_VERIFICATION,COMPLETED,UNDER_REVIEW,DOCUMENTS_REQUIRED,REJECTED,CANCELLED,SUBMITTED,PENDING',
            'pending_reason' => 'nullable|string|max:1000',
        ]);

        $status = $request->status;

        // 1. Save the new status and note
        $application = DB::transaction(function () use ($id, $status, $request): Application {
            $application = Application::with('service')
                ->where('assigned_to', Auth::id())
                ->lockForUpdate()
                ->findOrFail($id);

            $application->pending_reason = $request->pending_reason;

            if ($status === 'COMPLETED') {
                $application->markAsCompleted();
            } else {
                $application->update(['status' => $status]);
            }

            // 2. Log Activity
            activity('application')
                ->performedOn($application)
                ->causedBy(auth()->user())
                ->log('Operator updated status to '.$status.($request->pending_reason ? ' - '.$request->pending_reason : ''));

            return $application;
        });

        if ($status === 'COMPLETED') {
            if ($application->source === 'WEBSITE_DIRECT') {
                try {
                    $drupalUrl = config('services.easytax.drupal_webhook_url');
                    if ($drupalUrl) {
                        $deliverableUrl = $application->getFirstMediaUrl('deliverables') ?: ($application->getFirstMediaUrl('final_deliverables') ?: null);

                        Http::withHeaders([
                            'X-EasyTax-Secret' => config('services.easytax.external_secret'),
                        ])->timeout(10)->post($drupalUrl, [
                            'idempotency_key' => $application->idempotency_key,
                            'b2b_app_id' => $application->id,
                            'status' => 'COMPLETED',
                            'arn_number' => $application->arn_number ?? null,
                            'deliverable_url' => $deliverableUrl,
                            'completed_at' => $application->completed_at->toIso8601String(),
                        ]);
                    }
                } catch (\Exception $e) {
                    Log::error('Failed to sync completion webhook to Drupal: '.$e->getMessage());
                }
            }

            $emailKey = $application->service->applicant_email_field ?? null;
            $formData = is_string($application->form_data) ? json_decode($application->form_data, true) : ($application->form_data ?? []);

            $clientEmail = (! empty($emailKey) && isset($formData[$emailKey]))
                ? $formData[$emailKey]
                : ($formData['email'] ?? $formData['email_id'] ?? $formData['applicant_email'] ?? $application->customer_email ?? null);

            $clientName = $formData['applicant_name'] ?? $formData['name'] ?? $formData['full_name'] ?? $formData['company_name'] ?? $formData['firm_name'] ?? $application->customer_name ?? 'Valued Client';
            $trackingUrl = URL::signedRoute('tracking.show', ['application' => $application->id]);

            if ($clientEmail && filter_var($clientEmail, FILTER_VALIDATE_EMAIL)) {
                try {
                    Mail::send('emails.application_completed', [
                        'application' => $application,
                        'clientName' => $clientName,
                        'trackingUrl' => $trackingUrl,
                    ], function ($message) use ($clientEmail, $application) {
                        $serviceName = $application->service_name_fallback ?: ($application->service->name ?? 'Service');
                        $message->to($clientEmail)
                            ->subject("Completed: Your {$serviceName} Application");
                    });
                    Log::info("Completion email sent to {$clientEmail} for App #{$application->id}");
                } catch (\Exception $e) {
                    Log::error("Email failed for App #{$application->id}: ".$e->getMessage());
                }
            }
        }

        return back()->with('success', 'Application status updated successfully.');
    }
    // ==========================================
    // DOCUMENT MANAGEMENT
    // ==========================================

    public function uploadDocument(Request $request, $id)
    {
        // Security: Ensure task is assigned to this operator
        $application = Application::where('id', $id)->where('assigned_to', Auth::id())->firstOrFail();

        $request->validate([
            'document' => 'nullable|file|mimetypes:application/pdf,application/octet-stream,image/jpeg,image/png|extensions:pdf,png,jpg,jpeg|max:5120',
            'ack_file' => 'nullable|file|mimetypes:application/pdf,application/octet-stream|extensions:pdf|max:5120',
            'computation_file' => 'nullable|file|mimetypes:application/pdf,application/octet-stream|extensions:pdf|max:5120',
            'moa_file' => 'nullable|file|mimetypes:application/pdf,application/octet-stream,application/msword,application/vnd.openxmlformats-officedocument.wordprocessingml.document|extensions:pdf,doc,docx|max:5120',
            'aoa_file' => 'nullable|file|mimetypes:application/pdf,application/octet-stream,application/msword,application/vnd.openxmlformats-officedocument.wordprocessingml.document|extensions:pdf,doc,docx|max:5120',
        ]);

        if ($request->hasFile('document')) {
            $application->addMediaFromRequest('document')->toMediaCollection('admin_uploads', 'private');
        }
        if ($request->hasFile('ack_file')) {
            $application->addMediaFromRequest('ack_file')->toMediaCollection('itr_acknowledgement', 'private');
        }
        if ($request->hasFile('computation_file')) {
            $application->addMediaFromRequest('computation_file')->toMediaCollection('computation_sheet', 'private');
        }
        if ($request->hasFile('moa_file')) {
            $application->addMediaFromRequest('moa_file')->toMediaCollection('moa_document', 'private');
        }
        if ($request->hasFile('aoa_file')) {
            $application->addMediaFromRequest('aoa_file')->toMediaCollection('aoa_document', 'private');
        }

        return back()->with('success', 'Document uploaded successfully.');
    }

    public function deleteDocument($mediaId)
    {
        $media = Media::findOrFail($mediaId);
        $application = Application::findOrFail($media->model_id);

        // Security: Only the assigned operator can delete docs
        if ($application->assigned_to !== Auth::id()) {
            abort(403, 'Unauthorized action.');
        }

        $media->delete();

        return back()->with('success', 'Document removed.');
    }

    public function viewDocument($mediaId)
    {
        $media = Media::findOrFail($mediaId);
        $application = Application::findOrFail($media->model_id);

        if ($application->assigned_to !== Auth::id()) {
            abort(403, 'Unauthorized action.');
        }

        $headers = [];
        if (Str::endsWith(strtolower($media->file_name), '.pdf')) {
            $headers['Content-Type'] = 'application/pdf';
        }

        return response()->file($media->getPath(), $headers)->setContentDisposition('inline', $media->file_name);
    }

    public function downloadDocument($mediaId)
    {
        $media = Media::findOrFail($mediaId);
        $application = Application::findOrFail($media->model_id);

        if ($application->assigned_to !== Auth::id()) {
            abort(403, 'Unauthorized action.');
        }

        return response()->download($media->getPath(), $media->file_name);
    }

    // ==========================================
    // BALANCE SHEET GENERATION
    // ==========================================

    public function balanceSheet($id)
    {
        // Security Check
        $application = Application::with('service')->where('id', $id)->where('assigned_to', Auth::id())->firstOrFail();
        $liveUrl = EasyTaxToolBridge::buildSignedUrl('balance-sheet', $application);

        return redirect()->away($liveUrl);
    }

    public function generateBalanceSheet(Request $request, $id)
    {
        $application = Application::where('id', $id)->where('assigned_to', Auth::id())->firstOrFail();

        $data = $request->all();

        // 1. Calculate P&L Totals
        $grossProfit = ($data['sales'] + $data['closing_stock']) - ($data['opening_stock'] + $data['purchases'] + $data['direct_expenses']);
        $tradingTotal = $data['sales'] + $data['closing_stock'];

        $expenses = $data['salaries'] + $data['electricity'] + $data['shop_rent'] + $data['telephone_internet'] + $data['printing_stationery'] + $data['repairs_maintenance'] + $data['interest_on_loan'] + $data['other_expenses'];
        $netProfit = ($grossProfit + $data['interest_income'] + $data['other_income']) - $expenses;
        $pnlTotal = $expenses + $netProfit;

        // 2. Calculate Balance Sheet Totals
        $closingCapital = $data['opening_capital'] + $netProfit - $data['drawings'];
        $capitalTotal = $data['drawings'] + $closingCapital;

        $bsTotal = $closingCapital + $data['bank_loan'] + $data['other_loans'] + $data['sundry_creditors'] + $data['other_current_liabilities'];

        // Retrieve Applicant Name/PAN safely from JSON
        $formData = is_string($application->form_data) ? json_decode($application->form_data, true) : ($application->form_data ?? []);
        $applicantName = $formData['applicant_name'] ?? $formData['name'] ?? 'Client';
        $panNumber = $formData['pan_number'] ?? $formData['pan'] ?? 'N/A';

        // 3. Generate PDF
        $pdf = \PDF::loadView('team.applications.pdf.balance_sheet', compact(
            'application', 'data', 'grossProfit', 'tradingTotal',
            'netProfit', 'pnlTotal', 'closingCapital', 'capitalTotal',
            'bsTotal', 'applicantName', 'panNumber'
        ));

        // Return inline view or force download
        return $pdf->stream('Balance_Sheet_'.$applicantName.'.pdf');
    }
}

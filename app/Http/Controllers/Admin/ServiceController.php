<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\StoreServiceRequest;
use App\Http\Requests\Admin\UpdateServiceRequest;
use App\Models\Service;
use App\Services\FormSchema;
use App\Services\ServiceRateCard;
use App\Services\SpecialistReview;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Yajra\DataTables\Facades\DataTables;

class ServiceController extends Controller
{
    /*
    |--------------------------------------------------------------------------
    | Services List
    |--------------------------------------------------------------------------
    */

    public function index()
    {
        return view('admin.services.index', ['reviewsEnabled' => (bool) SpecialistReview::enabled()]);
    }

    public function datatable()
    {
        $cards = app(ServiceRateCard::class)->published();
        $specialists = SpecialistReview::enabled();
        $services = Service::query()
            ->where(fn ($query) => $query->where('slug', 'not like', ServiceRateCard::PREFIX.'%')->orWhereIn('id', array_keys($cards + $specialists)))
            ->withCount(['applications' => function ($query) {
                // Hide Draft, Failed, and Canceled from the total count
                $query->whereNotIn('status', ['draft', 'failed', 'canceled']);
            }]);

        return DataTables::of($services)

            // Map the calculated count so the frontend can read it
            ->addColumn('applications', function ($service) {
                return $service->applications_count;
            })

            ->editColumn('active', fn ($service): bool => $service->active || isset($cards[$service->id]) || isset($specialists[$service->id]))
            ->editColumn('price', function ($service) use ($cards, $specialists): ?float {
                if (isset($specialists[$service->id])) {
                    return null;
                }

                return isset($cards[$service->id]) ? min(array_column($cards[$service->id]['rates'], 'fee_paise')) / 100 : (float) $service->price;
            })
            ->addColumn('commission_display', function ($service) use ($cards, $specialists) {
                if (isset($specialists[$service->id])) {
                    return 'By quote';
                }
                if (isset($cards[$service->id])) {
                    return 'By tier';
                }
                if ($service->commission_type === 'percentage') {
                    return $service->commission_value.'%';
                }

                return '₹'.number_format($service->commission_value, 2);
            })

            // THE FIX: Stop Laravel from running SQL text searches on these virtual columns
            ->filterColumn('applications', function ($query, $keyword) { /* Do nothing */
            })
            ->filterColumn('commission_display', function ($query, $keyword) { /* Do nothing */
            })

            ->addColumn('action', function ($service) {
                if (str_starts_with($service->slug, ServiceRateCard::PREFIX)) {
                    $slug = substr($service->slug, strlen(ServiceRateCard::PREFIX));

                    return '<a class="btn btn-sm btn-primary" href="'.route('admin.services.preview', $slug).'">Review form</a>';
                }
                $toggle = $service->active ? 'Deactivate' : 'Activate';

                return '
                    <a href="'.route('admin.services.show', $service).'"
                       class="btn btn-sm btn-primary">View</a>

                    <a href="'.route('admin.services.edit', $service).'"
                       class="btn btn-sm btn-warning">Edit</a>

                    <form method="POST"
                          action="'.route('admin.services.toggle-status', $service).'"
                          style="display:inline;">
                        '.csrf_field().method_field('PATCH').'
                        <button class="btn btn-sm btn-danger">'.$toggle.'</button>
                    </form>
                ';
            })

            ->rawColumns(['action'])

            ->make(true);
    }

    /*
    |--------------------------------------------------------------------------
    | Create Service
    |--------------------------------------------------------------------------
    */

    public function create()
    {
        return view('admin.services.create');
    }

    public function store(StoreServiceRequest $request): RedirectResponse
    {
        $data = $request->validated();

        // Safely catch the new dynamic field bypassing strict validation
        $data['primary_data_field'] = $request->input('primary_data_field');
        $data['whatsapp_number_field'] = $request->input('whatsapp_number_field'); // <-- ADD THIS LINE
        $data['sort_order'] = $request->input('sort_order', 0);
        $data['applicant_email_field'] = $request->input('applicant_email_field');

        $formSchema = json_decode($data['form_schema'] ?? '[]', true);
        unset($data['form_schema']);
        if (! is_array($formSchema)) {
            throw ValidationException::withMessages(['form_schema' => 'Invalid form definition.']);
        }

        $service = DB::transaction(function () use ($data, $formSchema): Service {
            $service = Service::create($data);
            if (! empty($formSchema['sections']) || ! empty($formSchema['documents'])) {
                app(FormSchema::class)->create($service->slug, $formSchema);
            }

            return $service;
        });

        return redirect()
            ->route('admin.services.show', $service)
            ->with('success', 'Service created successfully.');
    }

    /*
    |--------------------------------------------------------------------------
    | Show Service
    |--------------------------------------------------------------------------
    */

    public function show(Service $service)
    {
        $formConfig = config("service_forms.{$service->slug}");

        $stats = [
            'total_applications' => $service->applications()
                ->whereNotIn('status', ['draft', 'failed', 'canceled'])
                ->count(),
            'total_revenue' => $service->applications()
                ->whereNotIn('status', ['draft', 'failed', 'canceled'])
                ->sum(DB::raw('amount - commission_amount')),
        ];

        return view('admin.services.show', compact('service', 'formConfig', 'stats'));
    }

    /*
    |--------------------------------------------------------------------------
    | Edit Service
    |--------------------------------------------------------------------------
    */

    public function edit(Service $service)
    {
        abort_if(str_starts_with($service->slug, ServiceRateCard::PREFIX), 404);

        $formConfig = config("service_forms.{$service->slug}");

        $state = app(FormSchema::class)->state($service->slug);
        $formConfig = $state['draft'] ?? $formConfig;

        return view('admin.services.edit', compact('service', 'formConfig', 'state'));
    }

    public function saveForm(Request $request, Service $service, FormSchema $builder): RedirectResponse
    {
        abort_if(str_starts_with($service->slug, ServiceRateCard::PREFIX), 404);

        $data = $request->validate([
            'operation' => 'required|in:publish,draft,restore',
            'form_schema' => 'required|json',
            'revision' => 'required|string',
            'version' => 'nullable|string',
        ]);
        $schema = $data['operation'] === 'restore' ? ['version' => $data['version'] ?? ''] : json_decode($data['form_schema'], true);
        abort_unless(is_array($schema) && is_array(config("service_forms.{$service->slug}")), 422);
        $builder->save($service->slug, $data['operation'], $schema, $data['revision']);

        return back()->with('success', $data['operation'] === 'draft' ? 'Form draft saved.' : 'Form published.');
    }

    public function update(UpdateServiceRequest $request, Service $service)
    {
        abort_if(str_starts_with($service->slug, ServiceRateCard::PREFIX), 404);

        $data = $request->validated();

        unset($data['form_schema']);
        if (config("service_forms.{$service->slug}") && $service->slug !== $data['slug']) {
            throw ValidationException::withMessages(['slug' => 'Keep the existing service key to preserve form bindings.']);
        }

        // Safely catch the new dynamic fields
        $data['primary_data_field'] = $request->input('primary_data_field');
        $data['whatsapp_number_field'] = $request->input('whatsapp_number_field');
        $data['applicant_email_field'] = $request->input('applicant_email_field');
        $data['sort_order'] = $request->input('sort_order', 0);

        $service->update($data);

        // ==========================================
        // SAVE ENTERPRISE PRICING MATRIX
        // ==========================================
        if ($request->has('pricing_rules')) {
            $service->pricingRules()->delete();

            foreach ($request->pricing_rules as $rule) {
                if (isset($rule['base_price']) && $rule['base_price'] !== null) {
                    $service->pricingRules()->create([
                        // GST Fields
                        'gst_type' => empty($rule['gst_type']) ? null : $rule['gst_type'],
                        'turnover' => empty($rule['turnover']) ? null : $rule['turnover'],
                        'frequency' => empty($rule['frequency']) ? null : $rule['frequency'],
                        'plan' => empty($rule['plan']) ? null : $rule['plan'],

                        // ITR Fields (NEW)
                        'itr_type' => empty($rule['itr_type']) ? null : $rule['itr_type'],
                        'user_type' => empty($rule['user_type']) ? null : $rule['user_type'],
                        'itr_salary' => empty($rule['itr_salary']) ? null : $rule['itr_salary'],
                        'itr_business' => empty($rule['itr_business']) ? null : $rule['itr_business'],
                        'itr_capital_gains' => empty($rule['itr_capital_gains']) ? null : $rule['itr_capital_gains'],
                        'itr_50l' => empty($rule['itr_50l']) ? null : $rule['itr_50l'],

                        // Pricing Math
                        'base_price' => $rule['base_price'],
                        'commission_amount' => empty($rule['commission_amount']) ? 0 : $rule['commission_amount'],
                    ]);
                }
            }
        }
        // ==========================================

        return redirect()
            ->route('admin.services.show', $service)
            ->with('success', 'Service updated successfully.');
    }
    /*
    |--------------------------------------------------------------------------
    | Toggle Status
    |--------------------------------------------------------------------------
    */

    public function toggleStatus(Service $service)
    {
        abort_if(str_starts_with($service->slug, ServiceRateCard::PREFIX), 404);

        $service->active = ! $service->active;
        $service->save();

        return back()->with('success', 'Service status updated.');
    }
}

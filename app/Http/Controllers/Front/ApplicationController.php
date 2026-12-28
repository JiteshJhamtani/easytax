<?php

namespace App\Http\Controllers\Front;

use App\Enums\ApplicationStatus;
use App\Enums\PaymentStatus;
use App\Http\Controllers\Controller;
use App\Models\AgentMarginLog;
use App\Models\Application;
use App\Models\GstReminder;
use App\Models\PaymentLog;
use App\Models\Service;
use App\Models\User;
use App\Notifications\ApplicationSubmittedNotification;
use App\Services\AgentFormDrafts;
use App\Services\ApplicationDocumentService;
use App\Services\ApplicationLogger;
use App\Services\ApplicationPricing;
use App\Services\ClientIdentity;
use App\Services\DraftAttachments;
use App\Services\FormValidator;
use App\Services\ParentMarginRefundService;
use App\Services\RazorpayService;
use App\Services\ServiceCoupon;
use App\Services\ServiceRateCard;
use App\Services\SpecialistReview;
use App\Services\SubAgentPricingService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use stdClass;

class ApplicationController extends Controller
{
    /*
    |--------------------------------------------------------------------------
    | Store Application & Initiate Razorpay Order new feature for controller

    |--------------------------------------------------------------------------
    */
    public function store(
        Request $request,
        string $slug,
        FormValidator $validator,
        ApplicationDocumentService $applicationDocumentService
    ): RedirectResponse {
        Log::info("Application submission started for slug: {$slug}");

        $service = $request->attributes->get('catalog_service') ?? Service::where('slug', $slug)
            ->where('active', true)
            ->firstOrFail();

        abort_if(in_array(str_replace('_', '-', $service->slug), ['project-report', 'balance-sheet'], true), 404);

        $draftId = $request->validate(['draft_id' => 'nullable|uuid'])['draft_id'] ?? null;
        if (($request->attributes->get('rate_card')['review'] ?? false) || $request->input('rate_key') === '__specialist_request') {
            $request->validate(['draft_id' => 'required|uuid']);
        }
        if (! $draftId) {
            abort_if($request->filled('reuse'), 422);
            $validated = $validator->validate($service->slug, $request->all());

            return $this->checkout($request, $service, $validated, $applicationDocumentService);
        }

        $key = 'agent:'.hash('sha256', $request->user()->id.':'.$service->id.':'.$draftId);
        $lock = Cache::lock($key, 120);
        if (! $lock->get()) {
            return back()->with('error', 'This application is already being submitted. Check My Applications before retrying.');
        }

        try {
            $existing = Application::withTrashed()->where('idempotency_key', $key)->first();
            if ($existing) {
                if ($existing->trashed()) {
                    return to_route('services.show', $service->slug)->with('error', 'That application was removed. Start a new application.');
                }

                return to_route('agent.applications.show', $existing)->with('success', 'This application has already been submitted.');
            }

            $input = $request->all();
            $retained = $request->validate(['retained' => 'sometimes|array|max:100', 'retained.*' => 'string|size:32'])['retained'] ?? [];
            if ($retained) {
                $saved = app(DraftAttachments::class)->restore($request->user()->id, $slug, $draftId, $retained);
                $input['documents'] = array_replace($saved, $request->file('documents', []));
                $request->attributes->set('draft_uploads', $saved);
            }
            $copies = app(ClientIdentity::class)->copies($request->user(), $slug, $input);
            if ($copies) {
                $input['documents'] = array_replace($input['documents'] ?? [], $copies);
                $request->attributes->set('draft_uploads', array_replace($request->attributes->get('draft_uploads', []), $copies));
            }
            $validated = $validator->validate($slug, $input);
            if ($request->boolean('skip_history')) {
                $validated['_skip_history'] = true;
            }
            if ($copies) {
                $validated['_reused_identity'] = array_keys($copies);
            }

            return $this->checkout($request, $service, $validated, $applicationDocumentService, $key);
        } finally {
            $lock->release();
        }
    }

    private function checkout(Request $request, Service $service, array $validated, ApplicationDocumentService $applicationDocumentService, ?string $key = null): RedirectResponse
    {
        $couponInput = $request->input('applied_coupon') ?? $request->input('coupon') ?? $request->input('coupon_code') ?? $request->input('code');
        if (filled($couponInput) && $request->attributes->has('rate_card')) {
            throw ValidationException::withMessages(['applied_coupon' => 'Coupons are unavailable for this service.']);
        }
        if (filled($couponInput)) {
            validator(['applied_coupon' => $couponInput], ['applied_coupon' => 'string|max:255'])->validate();
        }

        $save = fn (?stdClass $coupon): Application => $this->saveApplication($request, $service, $validated, $applicationDocumentService, $key, $coupon);

        try {
            $application = filled($couponInput)
                ? app(ServiceCoupon::class)->saveWithCoupon($couponInput, $service, $request->user(), $save)
                : $save(null);
        } catch (ValidationException $error) {
            throw $error;
        } catch (\Throwable $error) {
            report($error);

            return back()->with('error', 'Unable to save the application and documents. Check your draft before trying again.');
        }

        if ($key !== null) {
            rescue(fn () => app(AgentFormDrafts::class)->forget($request->user()->id, $service->slug, $request->input('draft_id')));
        }

        // Use your existing Logger
        if (class_exists('\App\Helpers\ApplicationLogger')) {
            \App\Helpers\ApplicationLogger::log($application->id, 'application_created');
        }

        if ($request->attributes->get('rate_card')['review'] ?? false) {
            return to_route('agent.reviews.index')->with('success', 'Request received. Review the quote here before paying.');
        }

        // Create Razorpay order
        $receiptId = 'APP_'.$application->id.'_'.time();
        $razorpay = app(RazorpayService::class);

        $orderNotes = array_filter([
            'application_id' => (string) $application->id,
            'agent_id' => (string) $application->agent_id,
            'sub_agent_id' => $application->sub_agent_id ? (string) $application->sub_agent_id : null,
            'service_name' => (string) $service->name,
        ], fn ($val) => $val !== null && $val !== '');

        $orderResponse = $razorpay->createOrder(
            $receiptId,
            (int) $application->expected_amount_paise,
            $orderNotes
        );

        Log::info("Razorpay order creation response for application {$application->id}", $orderResponse);

        if (! $orderResponse['success']) {
            $application->update(['payment_status' => PaymentStatus::FAILED]);

            return to_route('agent.applications.show', $application)->with('error', 'Your application was saved. Please retry payment here.');
        }

        $application->update([
            'payment_reference' => $orderResponse['order_id'],
        ]);

        PaymentLog::create([
            'application_id' => $application->id,
            'transaction_id' => $receiptId,
            'event' => 'order_created',
            'status' => $orderResponse['status'] ?? null,
            'payload' => null,
            'response' => $orderResponse,
        ]);

        return back()->with('razorpay_order', [
            'order_id' => $orderResponse['order_id'],
            'amount' => $orderResponse['amount'],
            'currency' => $orderResponse['currency'],
            'application_id' => $application->id,
            'key_id' => config('razorpay.key_id'),
        ]);
    }

    private function saveApplication(Request $request, Service $service, array $validated, ApplicationDocumentService $applicationDocumentService, ?string $key, ?stdClass $coupon): Application
    {
        $slug = $service->slug;
        $consent = null;
        if ($service->slug === 'gst-registration') {
            $choice = $request->validate([
                'gst_reminder_choice' => ['required', 'array', 'size:1'],
                'gst_reminder_choice.0' => ['required', 'string', 'in:yes,no'],
            ], [
                'gst_reminder_choice.*' => 'Select Yes or No for the WhatsApp filing reminder.',
            ])['gst_reminder_choice'][0];
            $field = $service->whatsapp_number_field ?: 'mobile';
            $phone = GstReminder::phone($validated[$field] ?? null);
            if ($choice === 'yes' && ! $phone) {
                throw ValidationException::withMessages([$field => 'Provide a valid Indian mobile number for the WhatsApp reminder.']);
            }
            $consent = [
                'granted' => $choice === 'yes',
                'phone' => $phone,
                'recorded_by' => $request->user()->id,
                'recorded_at' => now()->toDateTimeString(),
            ];
        }

        $card = $request->attributes->get('rate_card');
        $snapshot = null;
        $couponBonus = $coupon?->bonus_amount ?? 0;
        $review = $card['review'] ?? false;
        if ($card && ! $review && $request->input('rate_key') === '__specialist_request') {
            if ((string) $card['version'] !== $request->input('rate_version') || ! SpecialistReview::enabled()) {
                throw ValidationException::withMessages(['rate' => 'Rates changed. Reload the form to see current fees.']);
            }
            try {
                app(ServiceRateCard::class)->quote($card, $validated, $request->user());
            } catch (ValidationException $error) {
                if (! isset($error->errors()['rate'])) {
                    throw $error;
                }
                $review = true;
                $card['review'] = true;
                $request->attributes->set('rate_card', $card);
            }
            if (! $review) {
                throw ValidationException::withMessages(['rate' => 'The selected rate changed. Review the updated fee before submitting.']);
            }
        }
        if ($review) {
            $finalPrice = $commission = 0;
        } elseif ($card) {
            $snapshot = app(ServiceRateCard::class)->quote($card, $validated, $request->user());
            if ((string) $snapshot['payable'] !== $request->input('rate_payable') || $request->input('rate_key') !== $snapshot['key'] || (string) $snapshot['version'] !== $request->input('rate_version')) {
                throw ValidationException::withMessages(['rate' => 'The selected rate changed. Review the updated fee before submitting.']);
            }
            if ($request->user()->isSubAgent() && ($request->input('rate_fee') !== (string) $snapshot['fee']
                || $request->input('rate_commission') !== (string) $snapshot['commission'])) {
                throw ValidationException::withMessages(['rate' => 'Team pricing changed. Check your updated amount before submitting.']);
            }
            $finalPrice = $snapshot['base'] / 100;
            $commission = $snapshot['base_commission'] / 100;
        } else {
            $quote = ApplicationPricing::quote($service, $validated);
            $finalPrice = $quote['price'];
            $commission = $quote['commission'] + $couponBonus;
        }

        // Sub-Agent vs Direct Agent Pricing Resolution
        // ==========================================
        $currentUser = auth()->user();
        $isSubAgent = $currentUser && $currentUser->isSubAgent();
        $agentId = $isSubAgent ? $currentUser->effectiveParentId() : auth()->id();
        $subAgentId = $isSubAgent ? $currentUser->id : null;

        $subAgentAmount = null;
        $subAgentCommission = null;
        $companyMinimumAmount = null;
        $parentMargin = 0.0;

        if ($review) {
            $amountToPay = $companyMinimumAmount = 0;
        } elseif ($snapshot) {
            $amountToPay = $snapshot['payable'] / 100;
            $companyMinimumAmount = $snapshot['minimum'] / 100;
            $parentMargin = $snapshot['margin'] / 100;
            if ($isSubAgent) {
                $subAgentAmount = $snapshot['fee'] / 100;
                $subAgentCommission = $snapshot['commission'] / 100;
            }
        } elseif ($isSubAgent) {
            $pricingService = app(SubAgentPricingService::class);
            $pricing = $pricingService->resolveForSubAgent($service, $currentUser, (float) $finalPrice, (float) $commission);

            $amountToPay = $pricing['sub_agent_payable'];
            $subAgentAmount = $pricing['sub_agent_price'];
            $subAgentCommission = $pricing['sub_agent_commission'];
            $companyMinimumAmount = $pricing['company_minimum'];
            $parentMargin = $pricing['parent_margin'];
        } else {
            // Amount to charge via Razorpay for parent / direct agent
            $amountToPay = max(0, $finalPrice - $commission);
            $companyMinimumAmount = $amountToPay;
        }

        $agentNotes = $request->input('agent_notes') ?? $request->input('remarks') ?? $request->input('notes') ?? $request->input('message');
        if (! empty($agentNotes) && is_string($agentNotes)) {
            $agentNotes = strip_tags(trim($agentNotes));
            $validated['agent_notes'] = $agentNotes;
        } else {
            $agentNotes = null;
        }

        $attributes = [
            ...($consent === null ? [] : ['gst_whatsapp_consent' => $consent]),
            'expected_amount_paise' => (int) round($amountToPay * 100),
            'agent_id' => $agentId,
            'sub_agent_id' => $subAgentId,
            'service_id' => $service->id,
            'form_data' => $validated,
            'agent_notes' => $agentNotes,
            'amount' => $finalPrice,
            'commission_amount' => $commission,
            'sub_agent_amount' => $subAgentAmount,
            'sub_agent_commission' => $subAgentCommission,
            'company_minimum_amount' => $companyMinimumAmount,
            'parent_margin' => $parentMargin,
            'parent_margin_status' => $parentMargin > 0 ? 'PENDING' : 'NONE',

            // ── SAVE COUPON TO DATABASE ──
            'coupon_id' => $coupon?->id,
            'coupon_bonus' => $couponBonus,
            // ─────────────────────────────

            'status' => ApplicationStatus::DRAFT,
            'payment_status' => PaymentStatus::PENDING,
            'idempotency_key' => $key,
        ];

        return DB::transaction(function () use ($attributes, $applicationDocumentService, $request, $slug, $snapshot, $card): Application {
            if ($snapshot) {
                $published = DB::table('service_rate_cards')->where('service_id', $attributes['service_id'])->sharedLock()->value('published');
                if (! $published || json_decode($published, true, flags: JSON_THROW_ON_ERROR)['version'] !== $snapshot['version']
                    || app(ServiceRateCard::class)->quote($card, $attributes['form_data'], $request->user()) !== $snapshot) {
                    throw ValidationException::withMessages(['rate' => 'This rate is no longer available. Reload the service catalogue.']);
                }
            }
            $case = Application::create($attributes);
            if ($card['review'] ?? false) {
                SpecialistReview::open($case, $card);
            }
            if ($snapshot) {
                DB::table('application_rate_snapshots')->insert([
                    'application_id' => $case->id,
                    'quote' => json_encode($snapshot + ['schema' => $card['schema']], JSON_THROW_ON_ERROR),
                    'created_at' => now(),
                ]);
            }
            try {
                $applicationDocumentService->handleUploads($case, $request, $slug);
            } catch (\Throwable $error) {
                // Database rollback cannot remove private files that have already been copied.
                foreach ($case->media()->get() as $file) {
                    rescue(fn () => $file->delete());
                }
                throw $error;
            }

            return $case;
        });
    }
    /*
    |--------------------------------------------------------------------------
    | Payment Success Callback (from Razorpay frontend)
    |--------------------------------------------------------------------------
    */

    public function paymentSuccess(Request $request)
    {
        $validated = $request->validate([
            'razorpay_payment_id' => 'required|string',
            'razorpay_order_id' => 'required|string',
            'razorpay_signature' => 'required|string',
        ]);

        $userId = auth()->id();
        $application = Application::where('payment_reference', $validated['razorpay_order_id'])
            ->where(function ($q) use ($userId) {
                $q->where('agent_id', $userId)
                    ->orWhere('sub_agent_id', $userId);
            })
            ->firstOrFail();

        if ($this->isClosedCatalogueOrder($application)) {
            return redirect()->route('payment.result', ['txn' => $application->payment_reference])
                ->with('error', 'This order is closed.');
        }

        // Verify signature
        $razorpay = app(RazorpayService::class);
        $isValid = $razorpay->verifySignature(
            $validated['razorpay_order_id'],
            $validated['razorpay_payment_id'],
            $validated['razorpay_signature']
        );

        if (! $isValid) {
            Log::error('Razorpay signature verification failed', $validated);

            return redirect()->route('payment.result', ['txn' => $application->payment_reference])
                ->with('error', 'Payment verification failed.');
        }

        // Fetch payment details
        $payment = $razorpay->fetchPayment($validated['razorpay_payment_id']);

        $expectedAmount = $this->expectedPaise($application);

        if (($payment['amount'] ?? 0) !== $expectedAmount) {
            Log::critical('Payment amount mismatch!', [
                'application_id' => $application->id,
                'expected' => $expectedAmount,
                'received' => $payment['amount'] ?? 0,
            ]);

            return redirect()->route('payment.result', ['txn' => $application->payment_reference])
                ->with('error', 'Payment amount verification failed. Contact support.');
        }

        if (($payment['status'] ?? null) === 'refunded' || ($payment['refund_status'] ?? null) === 'full') {
            Log::critical('Attempted to confirm refunded payment!', [
                'application_id' => $application->id,
                'payment_id' => $validated['razorpay_payment_id'],
            ]);

            return redirect()->route('payment.result', ['txn' => $application->payment_reference])
                ->with('error', 'This payment has been refunded and cannot be processed.');
        }

        // Orders created before the payment_capture flag was added may still authorize
        // without capturing — capture server-side so Razorpay does not auto-refund.
        if (($payment['status'] ?? null) !== 'captured') {
            $captured = ($payment['status'] ?? null) === 'authorized'
                && $razorpay->capturePayment($validated['razorpay_payment_id'], $expectedAmount);

            if (! $captured) {
                Log::critical('Payment not captured — application left unpaid', [
                    'application_id' => $application->id,
                    'payment_id' => $validated['razorpay_payment_id'],
                    'payment_status' => $payment['status'] ?? null,
                ]);

                PaymentLog::create([
                    'application_id' => $application->id,
                    'transaction_id' => $validated['razorpay_payment_id'],
                    'event' => 'payment_capture_failed',
                    'status' => $payment['status'] ?? null,
                    'payload' => null,
                    'response' => $payment,
                ]);

                return redirect()->route('payment.result', ['txn' => $application->payment_reference])
                    ->with('error', 'Payment could not be confirmed. If money was deducted, it will be captured or auto-refunded — please contact support.');
            }
        }

        PaymentLog::create([
            'application_id' => $application->id,
            'transaction_id' => $validated['razorpay_payment_id'],
            'event' => 'payment_success',
            'status' => $payment['status'] ?? 'captured',
            'payload' => null,
            'response' => $payment,
        ]);

        $this->markApplicationPaid($application, 'Payment confirmed via Razorpay', 'payment_success');

        return redirect()->route('payment.result', ['txn' => $application->payment_reference]);
    }

    /*
    |--------------------------------------------------------------------------
    | Payment Failure Callback
    |--------------------------------------------------------------------------
    */

    public function paymentFailure(Request $request)
    {
        $orderId = $request->input('razorpay_order_id');

        if (! $orderId) {
            return redirect()->route('services.index')
                ->with('error', 'Invalid payment reference.');
        }

        $userId = auth()->id();
        $application = Application::where('payment_reference', $orderId)
            ->where(function ($q) use ($userId) {
                $q->where('agent_id', $userId)
                    ->orWhere('sub_agent_id', $userId);
            })
            ->first();

        if (! $application) {
            return redirect()->route('payment.result', ['txn' => $orderId]);
        }

        if ($application->payment_status === PaymentStatus::PAID) {
            return redirect()->route('payment.result', ['txn' => $orderId])
                ->with('success', 'Payment was successful and processed in the background.');
        }

        if ($application->payment_status === PaymentStatus::REFUNDED || $this->isClosedCatalogueOrder($application)) {
            return redirect()->route('payment.result', ['txn' => $orderId])
                ->with('error', $application->payment_status === PaymentStatus::REFUNDED
                    ? 'Payment for this application has been refunded.' : 'This order is closed.');
        }

        // 🟢 FALLBACK CHECK: If the frontend froze but the payment actually succeeded, check Razorpay directly
        $razorpay = app(RazorpayService::class);
        $paymentConfirmed = $razorpay->fetchOrderStatus($orderId) === 'paid';
        $inFlight = false;

        // A dismissed modal is not proof of failure: a payment on this order may be
        // captured, authorized (capture it now), or still mid-flight (e.g. UPI collect).
        if (! $paymentConfirmed) {
            $expectedAmount = $this->expectedPaise($application);

            foreach ($razorpay->fetchOrderPayments($orderId) as $orderPayment) {
                if ($orderPayment['amount'] !== $expectedAmount) {
                    continue;
                }

                if (($orderPayment['refund_status'] ?? null) === 'full' || ($orderPayment['status'] ?? null) === 'refunded') {
                    continue;
                }

                if ($orderPayment['status'] === 'captured') {
                    $paymentConfirmed = true;
                    break;
                }

                if ($orderPayment['status'] === 'authorized') {
                    $paymentConfirmed = $razorpay->capturePayment($orderPayment['id'], $expectedAmount);
                    $inFlight = ! $paymentConfirmed;
                    break;
                }

                if ($orderPayment['status'] === 'created') {
                    $inFlight = true;
                }
            }
        }

        if ($paymentConfirmed) {
            $this->markApplicationPaid($application, 'Payment confirmed via fallback check after modal closure', 'payment_success_fallback');

            return redirect()->route('payment.result', ['txn' => $orderId])
                ->with('success', 'Payment was successful and recovered automatically.');
        }

        if ($inFlight) {
            return redirect()->route('payment.result', ['txn' => $orderId])
                ->with('error', 'Your payment is still processing. Please wait a moment and check the status before retrying.');
        }

        DB::transaction(function () use ($application, $orderId, $request) {
            $lockedApplication = Application::where('id', $application->id)->lockForUpdate()->first();

            // 🛑 STRICT CHECK: Prevent overwriting a successful payment (e.g. if webhook already marked it PAID)
            if ($lockedApplication->payment_status === PaymentStatus::PAID || $this->isClosedCatalogueOrder($lockedApplication)) {
                return;
            }

            $lockedApplication->update(['payment_status' => PaymentStatus::FAILED]);

            PaymentLog::create([
                'application_id' => $lockedApplication->id,
                'transaction_id' => $orderId,
                'event' => 'payment_failed',
                'status' => 'failed',
                'payload' => $request->all(),
                'response' => null,
            ]);

            ApplicationLogger::log($lockedApplication->id, 'payment_failed');
        });

        return redirect()->route('payment.result', ['txn' => $orderId]);
    }

    /*
    |--------------------------------------------------------------------------
    | Payment Result Page
    |--------------------------------------------------------------------------
    */

    public function result(Request $request)
    {
        $transactionId = $request->query('txn');

        if (! $transactionId) {
            return view('agent.payment-result', [
                'application' => null,
                'error' => 'Invalid transaction reference.',
            ]);
        }

        $userId = auth()->id();
        $application = Application::where('payment_reference', $transactionId)
            ->where(function ($q) use ($userId) {
                $q->where('agent_id', $userId)
                    ->orWhere('sub_agent_id', $userId);
            })
            ->first();

        if (! $application) {
            return view('agent.payment-result', [
                'application' => null,
                'error' => 'Application not found.',
            ]);
        }

        return view('agent.payment-result', compact('application'));
    }

    /*
    |--------------------------------------------------------------------------
    | Retry Payment
    |--------------------------------------------------------------------------
    */

    public function retryPayment(Application $application)
    {
        $userId = auth()->id();
        if ($application->agent_id !== $userId && $application->sub_agent_id !== $userId) {
            abort(403);
        }

        $review = false;
        if (str_starts_with($application->service?->slug ?? '', ServiceRateCard::PREFIX)) {
            $review = DB::table('application_rate_snapshots')->where('application_id', $application->id)->where('quote->review', true)->exists();
            $receipt = $review ? app(ServiceRateCard::class)->snapshot($application->id) : [];
            if ($this->expectedPaise($application) < 100 || ($review && (! isset($receipt['accepted_at']) || $receipt['payable'] !== $this->expectedPaise($application)))) {
                return back()->with('error', 'Accept the specialist quote before payment.');
            }
        }
        if ($application->status === ApplicationStatus::CANCELLED) {
            return back()->with('error', 'Payment is unavailable for a cancelled application.');
        }
        if ($this->isClosedCatalogueOrder($application)) {
            return back()->with('error', 'This order is closed.');
        }
        if ($application->payment_status === PaymentStatus::PAID) {
            return back()->with('error', 'Payment already completed.');
        }

        $razorpay = app(RazorpayService::class);

        // A payment on the previous order may have succeeded after the browser gave
        // up (late webhook, slow UPI) — recover it instead of charging again.
        // Never recover a payment if the application was marked REFUNDED.
        $previous = $application->payment_reference && $application->payment_status !== PaymentStatus::REFUNDED
            ? $razorpay->fetchOrderStatus($application->payment_reference) : null;
        if ($previous === 'paid') {
            $this->markApplicationPaid($application, 'Payment recovered from previous order during retry', 'payment_success_retry_check');

            return back()->with('success', 'Your earlier payment was successful — no need to pay again.');
        }

        $amountPaise = $this->expectedPaise($application);
        if ($review && $application->payment_reference) {
            if (! in_array($previous, ['created', 'attempted'], true)) {
                return back()->with('error', 'Unable to confirm the previous payment. Please check again before paying.');
            }

            return back()->with('razorpay_order', [
                'order_id' => $application->payment_reference, 'amount' => $amountPaise, 'currency' => 'INR',
                'application_id' => $application->id, 'key_id' => config('razorpay.key_id'),
            ]);
        }
        $receiptId = 'APP_'.$application->id.'_RETRY_'.time();
        $retryNotes = array_filter([
            'application_id' => (string) $application->id,
            'agent_id' => (string) $application->agent_id,
            'sub_agent_id' => $application->sub_agent_id ? (string) $application->sub_agent_id : null,
            'retry' => true,
        ], fn ($val) => $val !== null && $val !== '');

        $orderResponse = $razorpay->createOrder(
            $receiptId,
            $amountPaise,
            $retryNotes
        );

        if (! $orderResponse['success']) {
            return back()->with('error', 'Retry failed. Please try again.')->withInput();
        }

        $retry = [
            'payment_reference' => $orderResponse['order_id'],
            'payment_status' => PaymentStatus::PENDING,
            'expected_amount_paise' => $amountPaise,
        ];
        if (str_starts_with($application->service?->slug ?? '', ServiceRateCard::PREFIX)) {
            $updated = Application::whereKey($application->id)
                ->where('payment_reference', $application->payment_reference)
                ->whereIn('payment_status', [PaymentStatus::PENDING, PaymentStatus::FAILED])
                ->where('status', '!=', ApplicationStatus::CANCELLED)
                ->update($retry);
            if (! $updated) {
                return back()->with('error', 'The order changed during retry. Refresh to check its status.');
            }
        } else {
            $application->update($retry);
        }

        PaymentLog::create([
            'application_id' => $application->id,
            'transaction_id' => $receiptId,
            'event' => 'retry_order_created',
            'response' => $orderResponse,
        ]);

        return back()->with('razorpay_order', [
            'order_id' => $orderResponse['order_id'],
            'amount' => $orderResponse['amount'],
            'currency' => $orderResponse['currency'],
            'application_id' => $application->id,
            'key_id' => config('razorpay.key_id'),
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | Webhook Handler (for server-side confirmation)
    |--------------------------------------------------------------------------
    */

    public function webhook(Request $request)
    {
        $payload = $request->getContent();
        $signature = $request->header('X-Razorpay-Signature');

        if (! is_string($signature) || $signature === '') {
            return response()->json(['error' => 'Missing signature'], 403);
        }

        $razorpay = app(RazorpayService::class);

        if (! $razorpay->verifyWebhook($payload, $signature)) {
            Log::error('Razorpay webhook signature verification failed');

            return response()->json(['error' => 'Invalid signature'], 403);
        }

        $data = json_decode($payload, true);
        $event = $data['event'] ?? null;

        Log::info('Razorpay webhook received', ['event' => $event, 'data' => $data]);

        // Handle payment.captured event
        if ($event === 'payment.captured') {
            $paymentId = $data['payload']['payment']['entity']['id'] ?? null;
            $orderId = $data['payload']['payment']['entity']['order_id'] ?? null;

            if (! $orderId) {
                return response()->json(['error' => 'Missing order_id'], 400);
            }

            $application = $this->findApplicationByOrderId($orderId);

            if (! $application) {
                Log::warning('Webhook: application not found for order', ['order_id' => $orderId]);

                return response()->json(['success' => true]);
            }

            $receivedAmount = $data['payload']['payment']['entity']['amount'] ?? 0;
            $expectedAmount = $this->expectedPaise($application);

            if ($receivedAmount !== $expectedAmount) {
                Log::critical('Webhook: Payment amount mismatch!', [
                    'application_id' => $application->id,
                    'expected' => $expectedAmount,
                    'received' => $receivedAmount,
                ]);

                return response()->json(['success' => true]);
            }

            if ($this->markApplicationPaid($application, 'Payment confirmed via Razorpay (Webhook)', 'payment_success_webhook')) {
                PaymentLog::create([
                    'application_id' => $application->id,
                    'transaction_id' => $paymentId,
                    'event' => 'webhook_captured',
                    'status' => 'captured',
                    'payload' => $data,
                    'response' => null,
                ]);
            }
        }

        // Handle payment.failed event
        if ($event === 'payment.failed') {
            $orderId = $data['payload']['payment']['entity']['order_id'] ?? null;

            if ($orderId) {
                $application = Application::where('payment_reference', $orderId)->first();

                if ($application) {
                    DB::transaction(function () use ($application, $data) {
                        $lockedApplication = Application::where('id', $application->id)->lockForUpdate()->first();

                        if ($lockedApplication->payment_status !== PaymentStatus::PAID && ! $this->isClosedCatalogueOrder($lockedApplication)) {
                            $lockedApplication->update(['payment_status' => PaymentStatus::FAILED]);

                            PaymentLog::create([
                                'application_id' => $lockedApplication->id,
                                'transaction_id' => $data['payload']['payment']['entity']['id'] ?? null,
                                'event' => 'webhook_failed',
                                'status' => 'failed',
                                'payload' => $data,
                                'response' => null,
                            ]);

                            ApplicationLogger::log($lockedApplication->id, 'payment_failed_webhook');
                        }
                    });
                }
            }
        }

        // Handle refund events (payment.refunded, refund.processed, refund.created)
        if (in_array($event, ['payment.refunded', 'refund.processed', 'refund.created'], true)) {
            $paymentId = $data['payload']['payment']['entity']['id'] ?? ($data['payload']['refund']['entity']['payment_id'] ?? null);
            $orderId = $data['payload']['payment']['entity']['order_id'] ?? null;
            $refundId = $data['payload']['refund']['entity']['id'] ?? null;

            $application = null;
            if ($orderId) {
                $application = $this->findApplicationByOrderId($orderId);
            }

            if (! $application && $paymentId) {
                $log = PaymentLog::where('transaction_id', $paymentId)->latest()->first();
                if ($log) {
                    $application = Application::find($log->application_id);
                }
            }

            if ($application) {
                DB::transaction(function () use ($application, $data, $event, $refundId, $paymentId) {
                    $lockedApplication = Application::where('id', $application->id)->lockForUpdate()->first();

                    if (str_starts_with($lockedApplication->service?->slug ?? '', ServiceRateCard::PREFIX)) {
                        if ($lockedApplication->payment_status === PaymentStatus::REFUNDED) {
                            return;
                        }
                        $payment = $data['payload']['payment']['entity'] ?? [];
                        $refund = $data['payload']['refund']['entity'] ?? [];
                        $refunded = $payment['amount_refunded'] ?? $refund['amount'] ?? null;
                        if ($event === 'refund.created' || ($payment['refund_status'] ?? null) === 'partial'
                            || $refunded !== $this->expectedPaise($lockedApplication)) {
                            PaymentLog::firstOrCreate([
                                'application_id' => $lockedApplication->id,
                                'transaction_id' => $refundId ?? $paymentId ?? $lockedApplication->payment_reference,
                                'event' => $event,
                            ], [
                                'status' => $event === 'refund.created' ? 'pending' : 'review',
                                'payload' => $data,
                            ]);

                            return;
                        }
                    }

                    $lockedApplication->update([
                        'payment_status' => PaymentStatus::REFUNDED,
                    ]);

                    if (in_array($lockedApplication->parent_margin_status, ['ACCRUED', 'PENDING'], true)) {
                        $lockedApplication->update(['parent_margin_status' => 'CANCELLED']);
                    }

                    // Void any unpaid accrued margins for parent / upline agents
                    AgentMarginLog::where('application_id', $lockedApplication->id)
                        ->where('status', 'ACCRUED')
                        ->update([
                            'status' => 'CANCELLED',
                            'notes' => DB::raw("CONCAT(COALESCE(notes, ''), ' [Application payment refunded via Razorpay Webhook ({$event})]')"),
                        ]);

                    PaymentLog::create([
                        'application_id' => $lockedApplication->id,
                        'transaction_id' => $refundId ?? $paymentId,
                        'event' => 'webhook_refunded',
                        'status' => 'refunded',
                        'payload' => $data,
                        'response' => null,
                    ]);

                    ApplicationLogger::log($lockedApplication->id, 'payment_refunded_webhook');

                    activity('application')
                        ->performedOn($lockedApplication)
                        ->log("Payment refunded via Razorpay Webhook ({$event})");
                });
            }
        }

        return response()->json(['success' => true]);
    }

    public function checkStatus($transactionId)
    {
        // 1. Try finding application via Razorpay order_id
        $userId = auth()->id();
        $application = Application::where('payment_reference', $transactionId)
            ->where(function ($q) use ($userId) {
                $q->where('agent_id', $userId)
                    ->orWhere('sub_agent_id', $userId);
            })
            ->first();

        if ($application) {
            $paymentStatus = strtolower($application->payment_status->value ?? 'pending');

            // ✅ Primary source of truth
            return response()->json([
                'status' => match ($paymentStatus) {
                    'paid', 'success', 'completed' => 'SUCCESS',
                    'failed', 'error' => 'FAILED',
                    default => 'PENDING'
                },
            ]);
        }

        // 2. Fallback: check Payment Logs (rare cases), scoped to the agent or sub-agent's own applications
        $userId = auth()->id();
        $log = PaymentLog::where('transaction_id', $transactionId)
            ->whereIn('application_id', Application::withTrashed()
                ->where(function ($q) use ($userId) {
                    $q->where('agent_id', $userId)
                        ->orWhere('sub_agent_id', $userId);
                })
                ->select('id'))
            ->latest()
            ->first();

        if ($log) {
            $logStatus = strtolower($log->status ?? 'pending');

            return response()->json([
                'status' => match ($logStatus) {
                    'paid', 'captured', 'success' => 'SUCCESS',
                    'failed', 'error' => 'FAILED',
                    default => 'PENDING'
                },
            ]);
        }

        // 3. If nothing found → still return PENDING (not FAILED)
        return response()->json([
            'status' => 'PENDING',

        ]);
    }

    /**
     * Mark an application as paid (idempotently, under a row lock) and notify admins.
     *
     * @return bool True if the application transitioned to PAID.
     */
    private function markApplicationPaid(Application $application, string $activityMessage, string $logEvent): bool
    {
        return DB::transaction(function () use ($application, $activityMessage, $logEvent) {
            $lockedApplication = Application::where('id', $application->id)->lockForUpdate()->first();

            if ($lockedApplication->payment_status === PaymentStatus::PAID || $this->isClosedCatalogueOrder($lockedApplication)) {
                return false;
            }

            $lockedApplication->update([
                'payment_status' => PaymentStatus::PAID,
                'status' => ApplicationStatus::SUBMITTED,
                'submitted_at' => now(),
            ]);

            activity('application')
                ->performedOn($lockedApplication)
                ->causedBy($lockedApplication->agent)
                ->log($activityMessage);

            $admins = User::where('role', 'ADMIN')->where('is_active', true)->get();
            Notification::send($admins, new ApplicationSubmittedNotification($lockedApplication));

            ApplicationLogger::log($lockedApplication->id, $logEvent);

            // Automated margin refund processing for parent agent
            if ($lockedApplication->sub_agent_id && (float) $lockedApplication->parent_margin > 0) {
                app(ParentMarginRefundService::class)->processMarginRefund($lockedApplication);
            }

            return true;
        });
    }

    private function isClosedCatalogueOrder(Application $application): bool
    {
        return ($application->payment_status === PaymentStatus::REFUNDED || $application->status === ApplicationStatus::CANCELLED)
            && str_starts_with($application->service?->slug ?? '', ServiceRateCard::PREFIX);
    }

    /**
     * The paise amount a Razorpay payment for this application must equal,
     * snapshotted at order creation so later admin edits cannot invalidate it.
     */
    private function expectedPaise(Application $application): int
    {
        if ($application->expected_amount_paise !== null) {
            return (int) $application->expected_amount_paise;
        }

        if ($application->sub_agent_id && $application->sub_agent_amount !== null) {
            return (int) round(max(0, (float) $application->sub_agent_amount - (float) ($application->sub_agent_commission ?? 0)) * 100);
        }

        return (int) round(max(0, (float) $application->amount - (float) $application->commission_amount) * 100);
    }

    /**
     * Resolve an application from a Razorpay order id, falling back to payment
     * logs for orders whose reference was overwritten by a later retry.
     */
    private function findApplicationByOrderId(string $orderId): ?Application
    {
        $application = Application::where('payment_reference', $orderId)->first();

        if ($application) {
            return $application;
        }

        $log = PaymentLog::where('response->order_id', $orderId)->latest()->first();

        return $log ? Application::find($log->application_id) : null;
    }

    /**
     * --- SECURE CLIENT TRACKING PAGE ---
     */
    public function track(Request $request, Application $application)
    {
        // 1. Verify the cryptographic signature so hackers can't guess URLs
        if (! $request->hasValidSignature()) {
            abort(403, 'This tracking link has expired or is invalid.');
        }

        // 2. Load the related data needed for the view
        $application->load(['service', 'agent']);

        // 3. Send them to the public tracking view
        return view('front.pages.applications.track', compact('application'));
    }
}

<?php

namespace App\Http\Controllers\Front;

use App\Enums\ApplicationStatus;
use App\FormEngine\Form;
use App\Http\Controllers\Controller;
use App\Http\Requests\ServiceCatalogueRequest;
use App\Http\Requests\ServiceQuoteRequest;
use App\Models\Application;
use App\Models\Gift;
use App\Models\Service;
use App\Models\SubAgentServicePricing;
use App\Services\AgentFormDrafts;
use App\Services\ClientIdentity;
use App\Services\EasyTaxToolBridge;
use App\Services\GiftPeriodResolver;
use App\Services\ServiceCatalogue;
use App\Services\ServiceRateCard;
use App\Services\SessionResolver;
use App\Services\SpecialistReview;
use App\Services\SubAgentPricingService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ServiceController extends Controller
{
    public function index(ServiceCatalogueRequest $request, ServiceRateCard $cards, ServiceCatalogue $catalogue): Response
    {
        $filters = array_filter($request->validated(), fn (?string $value): bool => $value !== null && $value !== '');
        if (($filters['type'] ?? null) === 'quote') {
            unset($filters['fee']);
        }
        $onlyNew = isset($filters['catalogue']);
        $specialists = SpecialistReview::enabled();
        $services = $catalogue->page($cards->published(), $specialists, $request->user(), $filters);
        $partial = $request->header('X-Service-Results') === '1';
        $shortcuts = $partial || $onlyNew ? [] : Service::where('active', true)->whereIn('slug', [
            'private-limited-company-registration', 'llp-registration', 'opc-registration', 'itr-filing', 'gst-return-filing',
        ])->pluck('name', 'slug')->all();

        return response()->view($partial ? 'front.pages.services.results' : 'front.pages.services.index',
            compact('services', 'onlyNew', 'filters', 'shortcuts', 'specialists'))
            ->header('Vary', 'X-Service-Results')
            ->header('Cache-Control', 'private, no-store');
    }

    private function ownApplications(Service $service): Builder
    {
        $user = Auth::user();

        return Application::query()
            ->where('service_id', $service->id)
            ->where('agent_id', $user->isSubAgent() ? $user->effectiveParentId() : $user->id)
            ->where('sub_agent_id', $user->isSubAgent() ? $user->id : null)
            ->whereNull('form_data->_skip_history')
            ->latest('id');
    }

    public function returningClient(Request $request, string $slug = 'itr-filing'): JsonResponse
    {
        $input = $request->validate([
            'pan_number' => ['required', 'string', 'regex:/^[A-Z]{5}[0-9]{4}[A-Z]$/iD'],
            'mobile' => 'required|digits:10',
        ]);
        abort_unless(in_array($slug, ['itr-filing', 'gst-registration', 'gst-return-filing', 'gst-annual-package', 'msme-udyam-registration'], true), 404);
        $service = Service::where('slug', $slug)->where('active', true)->firstOrFail();
        $application = $this->ownApplications($service)
            ->whereIn('form_data->pan_number', [strtoupper($input['pan_number']), strtolower($input['pan_number'])])
            ->where('form_data->mobile', $input['mobile'])
            ->when(in_array($slug, ['gst-return-filing', 'gst-annual-package']), fn ($query) => $query->where('form_data->gst_number', $request->validate(['gst_number' => 'required|string|size:15'])['gst_number']))
            ->first();
        $data = $application?->form_data ?? [];
        $keys = ['first_name', 'last_name', 'father_name', 'aadhaar_number', 'date_of_birth', 'email', 'pin_code', 'address', 'state', 'city', 'primary_bank'];
        foreach (['', '_2', '_3', '_4'] as $suffix) {
            foreach (['ifsc_code', 'bank_account_number', 'bank_account_type'] as $key) {
                $keys[] = $key.$suffix;
            }
        }
        if (empty($data['last_name']) && ! empty($data['applicant_name'])) {
            $data['last_name'] = $data['applicant_name'];
        }

        if ($slug !== 'itr-filing') {
            $keys = ['applicant_name', 'father_name', 'date_of_birth', 'residential_address', 'business_address', 'email', 'firm_name', 'contact_person', 'legal_name_of_business', 'trade_name', 'enterprise_name', 'state', 'district'];
        }
        $response = ['client' => collect($data)->only($keys)->filter()->all()];
        if ($request->routeIs('services.client-match')) {
            return response()->json(['matched' => ! empty($response['client'])])
                ->header('Cache-Control', 'private, no-store');
        }
        $identity = app(ClientIdentity::class);
        if ($application && $identity->matches($application, $request->user(), $input)) {
            $verified = $application->media->filter(fn ($file) => $identity->available($file))->mapWithKeys(fn ($file) => [$file->collection_name => $file->id]);
            if ($verified->isNotEmpty()) {
                $response['verified'] = $verified;
            }
        }

        return response()->json($response)
            ->header('Cache-Control', 'private, no-store');
    }

    public function quote(ServiceQuoteRequest $request, ServiceRateCard $cards): JsonResponse
    {
        try {
            $quote = $cards->quote($request->attributes->get('rate_card'), $request->validated('answers'), $request->user());
        } catch (ValidationException $error) {
            if (! isset($error->errors()['rate']) || ! SpecialistReview::enabled()) {
                throw $error;
            }

            return response()->json(['message' => $error->getMessage(), 'errors' => $error->errors(), 'review_available' => true], 422);
        }

        return response()->json(collect($quote)->only(['version', 'key', 'reason', 'fee', 'government', 'portal_tax', 'charge_label', 'total', 'commission', 'payable']));
    }

    public function show(Request $request, ServiceRateCard $cards, string $slug)
    {
        $card = $request->attributes->get('rate_card');
        $service = $request->attributes->get('catalog_service') ?? Service::where('slug', $slug)
            ->where('active', true)
            ->firstOrFail();

        $tool = str_replace('_', '-', $service->slug);
        if (in_array($tool, ['balance-sheet', 'project-report'], true)) {
            return redirect()->away(EasyTaxToolBridge::buildSignedUrl($tool));
        }

        if ($slug === 'itr-filing' && $request->filled('income') && ! $request->session()->hasOldInput()) {
            $path = ServiceCatalogue::INCOME_PATHS[$request->string('income')->toString()] ?? null;
            if ($path && $path[1]) {
                $request->attributes->set('income_suggestion', $path[1]);
            }
        }

        $form = Form::fromService($service);

        $currentUser = Auth::user();
        $hasCustomSubAgentPricing = false;
        $agentMinimum = 0.0;

        if ($card) {
            $service->price = ($card['review'] ?? false) ? 0 : $cards->startingFee($card, $currentUser);
            $companyMinimum = $amountToPay = $commissionAmount = 0;
        } elseif ($currentUser && $currentUser->isSubAgent()) {
            $pricing = SubAgentPricingService::resolveForSubAgent($service, $currentUser);
            // Isolate the minimum imposed by all ancestor rules, independent of the selected plan or coupon.
            $agentMinimum = SubAgentPricingService::resolveForSubAgent($service, $currentUser, overrideCompanyMinimum: 0.0)['sub_agent_payable'];
            $companyMinimum = $pricing['company_minimum'];
            $service->price = $pricing['sub_agent_price'];
            $service->commission_value = $pricing['sub_agent_commission'];
            $commissionAmount = $pricing['sub_agent_commission'];
            $amountToPay = $pricing['sub_agent_payable'];

            $hasCustomSubAgentPricing = SubAgentServicePricing::where('parent_agent_id', $currentUser->effectiveParentId())
                ->where('service_id', $service->id)
                ->where(function ($q) use ($currentUser) {
                    $q->where('sub_agent_id', $currentUser->id)
                        ->orWhereNull('sub_agent_id');
                })->exists();
        } else {
            $commissionAmount = $service->calculateCommission((float) $service->price);
            $amountToPay = max(0, $service->price - $commissionAmount);
            $companyMinimum = $amountToPay;
        }

        // Gift milestones (existing logic — keep as-is)
        $giftMilestones = $this->getGiftMilestones($service);

        $recent = $this->ownApplications($service)->limit(20)->get(['form_data'])->pluck('form_data');
        $clients = $recent->filter(fn ($data) => ! empty($data['pan_number']) && ! empty($data['mobile']))
            ->unique(fn ($data) => $data['pan_number'].'-'.$data['mobile'])
            ->map(fn ($data) => trim($data['applicant_name'] ?? $data['firm_name'] ?? (($data['first_name'] ?? '').' '.($data['last_name'] ?? ''))).' · PAN ••••••'.substr($data['pan_number'], -4).' · ••••••'.substr($data['mobile'], -4));
        $suggestions = collect(['state', 'district', 'occupation', 'enterprise_name', 'legal_name_of_business', 'first_name', 'last_name', 'applicant_name', 'mobile', 'email', 'address', 'city', 'business_name', 'firm_name', 'trade_name', 'contact_person'])
            ->mapWithKeys(fn (string $name): array => [$name => $recent->pluck($name)->filter(fn ($value): bool => is_string($value) && filled($value))->unique()->take(8)->values()])
            ->filter(fn ($values): bool => $values->isNotEmpty());
        $drafts = app(AgentFormDrafts::class)->listing($currentUser->id, $slug);

        return view('front.pages.services.show', compact(
            'card',
            'clients',
            'drafts',
            'suggestions',
            'service',
            'form',
            'commissionAmount',
            'amountToPay',
            'giftMilestones',
            'hasCustomSubAgentPricing',
            'agentMinimum',
            'companyMinimum',
        ));
    }
    // ── Gift milestone data for the progress bar ──────────────────────────

    // ── Gift milestone data for the progress bar ──────────────────────────
    private function getGiftMilestones(Service $service): array
    {
        $agent = Auth::user();

        // 1. Load active gifts where THIS service is part of the required conditions
        $gifts = Gift::where('is_active', true)
            ->whereHas('conditionGroups.conditions', function ($q) use ($service) {
                $q->where('service_id', $service->id);
            })
            ->with('conditionGroups.conditions')
            ->get()
            ->filter(function (Gift $gift) use ($service) {
                // THE FIX: Allow the gift to show up if this service is ANY part of the bundle.
                // (The old code forced it to ONLY be single-service gifts)
                $allServiceIds = $gift->conditionGroups
                    ->flatMap->conditions
                    ->pluck('service_id')
                    ->unique();

                return $allServiceIds->contains($service->id);
            });

        if ($gifts->isEmpty()) {
            return [];
        }

        $grouped = [];
        $session = SessionResolver::active();
        $periodResolver = app(GiftPeriodResolver::class);
        $annualPackageService = Service::where('slug', 'gst-annual-package')->first();

        foreach ($gifts->groupBy('period_type') as $periodType => $periodGifts) {

            [$from, $to] = $periodResolver->resolveInSession($periodType, $session);

            // 2. THE NEW UPSell LOGIC ("Same Client PAN Matching")
            $query = Application::where('agent_id', $agent->id)
                ->where('service_id', $service->id)
                ->where('status', ApplicationStatus::COMPLETED)
                ->whereBetween('completed_at', [$from, $to]);

            // If we are looking at GST Registration, ENFORCE the Annual Package PAN Match!
            if ($service->slug === 'gst-registration' && $annualPackageService) {
                $query->whereExists(function ($subquery) use ($agent, $annualPackageService) {
                    $subquery->select(DB::raw(1))
                        ->from('applications as app2')
                        ->where('app2.agent_id', $agent->id)
                        ->where('app2.service_id', $annualPackageService->id)
                        ->where('app2.status', ApplicationStatus::COMPLETED)
                        // This links them: Ensure the PAN Number in the JSON matches exactly!
                        ->whereRaw("JSON_UNQUOTE(JSON_EXTRACT(applications.form_data, '$.pan_number')) = JSON_UNQUOTE(JSON_EXTRACT(app2.form_data, '$.pan_number'))")
                        // Ensure it isn't empty
                        ->whereRaw("JSON_UNQUOTE(JSON_EXTRACT(applications.form_data, '$.pan_number')) IS NOT NULL");
                });
            }

            $count = $query->count();

            // 3. Sort milestones low → high
            $milestones = $periodGifts
                ->map(fn (Gift $g) => [
                    'id' => $g->id,
                    'name' => $g->name,
                    'min_count' => $g->conditionGroups
                        ->flatMap->conditions
                        ->where('service_id', $service->id) // Get threshold specifically for this service
                        ->min('min_count') ?? 0,
                    'icon' => $g->icon ?? '🎁',
                    'unlocked' => false,
                    'banner_url' => $g->hasMedia('gift_banner')
                        ? $g->getFirstMediaUrl('gift_banner')
                        : null,
                ])
                ->sortBy('min_count')
                ->values()
                ->map(function ($m) use ($count) {
                    $m['unlocked'] = $count >= $m['min_count'];
                    $m['needed'] = max(0, $m['min_count'] - $count);

                    return $m;
                })
                ->all();

            $maxThreshold = collect($milestones)->max('min_count');

            $grouped[] = [
                'period_type' => $periodType,
                'period_label' => $this->periodLabel($periodType),
                'period_range' => $periodType === 'session'
                    ? $session['label']
                    : $from->format('j M Y').' – '.$to->format('j M Y'),
                'count' => $count,
                'color' => substr($periodType, 0, 1),
                'max_threshold' => $maxThreshold,
                'progress_pct' => $maxThreshold > 0
                    ? min(100, round(($count / $maxThreshold) * 100))
                    : 100,
                'milestones' => $milestones,
                'unlocked_count' => collect($milestones)->where('unlocked', true)->count(),
            ];
        }

        $order = ['monthly' => 0, 'quarterly' => 1, 'yearly' => 2, 'session' => 3];
        usort(
            $grouped,
            fn ($a, $b) => ($order[$a['period_type']] ?? 9) <=> ($order[$b['period_type']] ?? 9)
        );

        return $grouped;
    }

    private function periodLabel(string $periodType): string
    {
        return match ($periodType) {
            'monthly' => 'This month',
            'quarterly' => 'This quarter',
            'yearly' => 'This year',
            'session' => SessionResolver::activeSessionLabel() === SessionResolver::current()['label'] ? 'Current Session' : 'Selected Session',
            default => ucfirst($periodType),
        };
    }
}

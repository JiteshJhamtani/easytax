<?php

namespace App\Http\Controllers\Agent;

use App\Http\Controllers\Controller;
use App\Http\Requests\Agent\SaveTeamRatesRequest;
use App\Models\Service;
use App\Models\SubAgentServicePricing;
use App\Models\User;
use App\Services\ServiceRateCard;
use App\Services\ServiceTeamRates;
use App\Services\SubAgentPricingService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class SubAgentPricingController extends Controller
{
    /**
     * Display the pricing configuration matrix for the parent agent's team.
     */
    public function index(Request $request, ServiceRateCard $cards, ServiceTeamRates $teams)
    {
        $parent = auth()->user();
        $subAgents = User::where('parent_id', $parent->id)->orderBy('name')->get();
        $selectedSubAgentId = $request->integer('sub_agent_id') ?: null;
        abort_if($selectedSubAgentId && ! $subAgents->contains('id', $selectedSubAgentId), 403);
        $tierForms = $teams->editor($cards->published(), $parent, $selectedSubAgentId);

        $services = Service::where('active', true)->orderBy('name')->get();

        // Load existing pricing rules for this parent (scoped optionally to specific sub-agent or agency-wide)
        $rulesQuery = SubAgentServicePricing::where('parent_agent_id', $parent->id);
        if ($selectedSubAgentId) {
            $rulesQuery->where('sub_agent_id', $selectedSubAgentId);
        } else {
            $rulesQuery->whereNull('sub_agent_id');
        }
        $existingRules = $rulesQuery->get()->keyBy('service_id');

        $pricingRows = $services->map(function ($service) use ($existingRules, $parent) {
            $basePrice = (float) $service->price;
            $baseCommission = (float) $service->calculateCommission($basePrice);

            if ($parent->parent_id) {
                $parentResolution = SubAgentPricingService::resolveForSubAgent($service, $parent);
                $myCost = $parentResolution['sub_agent_payable'];
            } else {
                $myCost = max(0.0, round($basePrice - $baseCommission, 2));
            }

            $rule = $existingRules->get($service->id);
            $subPrice = $rule ? (float) $rule->price : $basePrice;
            $subCommission = $rule ? (float) $rule->commission : $baseCommission;
            $subPayable = max(0.0, round($subPrice - $subCommission, 2));
            $margin = max(0.0, round($subPayable - $myCost, 2));

            return [
                'service_id' => $service->id,
                'service_name' => $service->name,
                'service_slug' => $service->slug,
                'base_price' => $basePrice,
                'base_commission' => $baseCommission,
                'company_minimum' => $myCost,
                'sub_price' => $subPrice,
                'sub_commission' => $subCommission,
                'sub_payable' => $subPayable,
                'margin' => $margin,
                'is_customized' => $rule !== null,
            ];
        });

        return view('agent.sub_agents.pricing', compact('tierForms', 'pricingRows', 'subAgents', 'selectedSubAgentId'));
    }

    public function updateTiers(SaveTeamRatesRequest $request, ServiceTeamRates $teams, string $slug): RedirectResponse
    {
        $teams->save($request->user(), $slug, $request->validated());

        return back()->with('success', 'Team prices saved for the selected service.');
    }

    /**
     * Save/update the team pricing rules.
     */
    public function update(Request $request, SubAgentPricingService $pricingService)
    {
        $parent = auth()->user();

        $data = $request->validate([
            'sub_agent_id' => 'nullable|exists:users,id',
            'pricing' => 'required|array|min:1',
            'pricing.*.service_id' => 'required|exists:services,id',
            'pricing.*.price' => 'required|numeric|min:0',
            'pricing.*.commission' => 'required|numeric|min:0',
        ]);

        $subAgentId = $data['sub_agent_id'] ?? null;
        if ($subAgentId) {
            // Verify this sub-agent belongs to the parent
            $subAgent = User::where('id', $subAgentId)->where('parent_id', $parent->id)->firstOrFail();
        }

        $services = Service::whereIn('id', collect($data['pricing'])->pluck('service_id'))->get()->keyBy('id');
        $errors = [];

        // Pre-validate all rules against the zero-loss company invariant & parent cost
        foreach ($data['pricing'] as $row) {
            $service = $services->get($row['service_id']);
            if (! $service) {
                continue;
            }

            if (str_starts_with($service->slug, ServiceRateCard::PREFIX)) {
                $errors[] = 'Set each package under Tiered services.';

                continue;
            }

            $price = (float) $row['price'];
            $commission = (float) $row['commission'];

            try {
                $pricingService->assertValidPricing($service, $price, $commission, $parent);
            } catch (\InvalidArgumentException $e) {
                $errors[] = "For {$service->name}: ".$e->getMessage();
            }
        }

        if (count($errors) > 0) {
            return back()->withInput()->with('error', implode('<br>', $errors));
        }

        // Save atomically
        DB::transaction(function () use ($data, $parent, $subAgentId) {
            foreach ($data['pricing'] as $row) {
                SubAgentServicePricing::updateOrCreate(
                    [
                        'parent_agent_id' => $parent->id,
                        'sub_agent_id' => $subAgentId,
                        'service_id' => $row['service_id'],
                    ],
                    [
                        'price' => $row['price'],
                        'commission' => $row['commission'],
                    ]
                );
            }
        });

        $targetText = $subAgentId ? 'for selected team member' : 'for entire agency team';

        return back()->with('success', "Team pricing rules {$targetText} updated successfully!");
    }
}

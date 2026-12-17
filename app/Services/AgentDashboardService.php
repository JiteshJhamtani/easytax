<?php

namespace App\Services;

use App\Enums\ApplicationStatus;
use App\Models\AgentMarginLog;
use App\Models\Application;
use App\Models\Gift;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class AgentDashboardService
{
    /**
     * Injecting the existing tools so we don't repeat code!
     */
    public function __construct(
        protected GiftEligibilityService $eligibilityService,
        protected GiftPeriodResolver $periodResolver
    ) {}

    // =========================================================================
    // 1. DASHBOARD STATS & CHARTS
    // =========================================================================

    public function getStats($agentId, ?string $sessionLabel = null, ?int $subAgentId = null)
    {
        $sessionLabel = $sessionLabel ?? SessionResolver::current()['label'];
        $cacheKey = $subAgentId
            ? "sub_agent_dashboard_stats_{$subAgentId}_{$sessionLabel}"
            : "agent_dashboard_stats_{$agentId}_{$sessionLabel}";

        return Cache::remember($cacheKey, 30, function () use ($agentId, $sessionLabel, $subAgentId) {
            $query = Application::query()->inSession($sessionLabel);

            if ($subAgentId) {
                $query->where('sub_agent_id', $subAgentId);
            } else {
                $query->where('agent_id', $agentId);
            }

            $commissionCol = $subAgentId ? 'COALESCE(sub_agent_commission, 0)' : 'commission_amount';

            return $query->selectRaw("
                    COUNT(*) as total_applications,
                    SUM(CASE WHEN status = 'COMPLETED' THEN 1 ELSE 0 END) as completed_applications,
                    SUM(CASE WHEN status = 'IN_PROGRESS' THEN 1 ELSE 0 END) as pending_applications,
                    SUM(CASE WHEN payment_status = 'PAID' THEN 1 ELSE 0 END) as successful_payments,
                    SUM({$commissionCol}) as total_commission,
                    SUM(CASE WHEN payout_id IS NULL THEN {$commissionCol} ELSE 0 END) as pending_commission,
                    SUM(CASE WHEN payout_id IS NOT NULL THEN {$commissionCol} ELSE 0 END) as paid_commission,
                    SUM(parent_margin) as total_parent_margin
                ")
                ->first();
        });
    }

    public function getMonthlyApplications($agentId, ?string $sessionLabel = null, ?int $subAgentId = null)
    {
        $sessionLabel = $sessionLabel ?? SessionResolver::current()['label'];

        $query = Application::select(
            DB::raw('MONTH(created_at) as month'),
            DB::raw('COUNT(*) as total')
        )->inSession($sessionLabel);

        if ($subAgentId) {
            $query->where('sub_agent_id', $subAgentId);
        } else {
            $query->where('agent_id', $agentId);
        }

        return $query->groupBy('month')
            ->orderBy('month')
            ->get();
    }

    public function getRecentApplications($agentId, ?string $sessionLabel = null, ?int $subAgentId = null)
    {
        $sessionLabel = $sessionLabel ?? SessionResolver::current()['label'];

        $query = Application::with('service')->inSession($sessionLabel);

        if ($subAgentId) {
            $query->where('sub_agent_id', $subAgentId);
        } else {
            $query->where('agent_id', $agentId);
        }

        return $query->latest()
            ->limit(10)
            ->get();
    }

    public function getTeamStats(int $parentAgentId, ?string $sessionLabel = null): array
    {
        $sessionLabel = $sessionLabel ?? SessionResolver::current()['label'];

        $parent = User::find($parentAgentId);
        $subAgents = User::where('parent_id', $parentAgentId)->get();
        $totalMembers = $subAgents->count();
        $activeMembers = $subAgents->where('is_active', true)->count();

        $descendantIds = $parent ? AgentLineageService::getDescendantIds($parent) : [];
        $appsQuery = Application::whereIn('sub_agent_id', empty($descendantIds) ? [0] : $descendantIds)
            ->inSession($sessionLabel);

        $teamAppsCount = (clone $appsQuery)->count();
        $teamMarginEarned = AgentMarginLog::where('parent_agent_id', $parentAgentId)
            ->where('status', '!=', 'CANCELLED')
            ->sum('margin_amount');

        return [
            'total_members' => $totalMembers,
            'active_members' => $activeMembers,
            'team_applications' => $teamAppsCount,
            'team_margin_earned' => (float) $teamMarginEarned,
        ];
    }

    // =========================================================================
    // 2. GIFT MILESTONE LOGIC
    // =========================================================================

    public function getMilestoneGroups(int $agentId, ?string $sessionLabel = null): array
    {
        $gifts = Gift::where('is_active', true)
            ->with('conditionGroups.conditions.service', 'media')
            ->get();

        if ($gifts->isEmpty()) {
            return [];
        }

        $session = $sessionLabel === null ? null : SessionResolver::fromLabel($sessionLabel);
        $session ??= SessionResolver::current();

        $periods = $gifts->pluck('period_type')->unique()->mapWithKeys(fn (string $periodType): array => [
            $periodType => $this->periodResolver->resolveInSession($periodType, $session),
        ])->all();

        $counts = $this->getSubmissionCountsByPeriod($agentId, $gifts, $periods);
        $groups = $this->processGiftsIntoGroups($gifts, $counts, $periods, $session['label']);

        return $this->sortGroups($groups);
    }

    protected function getSubmissionCountsByPeriod(int $agentId, Collection $gifts, array $periods): array
    {
        $allServiceIds = $gifts->flatMap->conditionGroups
            ->flatMap->conditions
            ->pluck('service_id')
            ->unique();

        $counts = [];

        foreach ($periods as $periodType => [$from, $to]) {
            $counts[$periodType] = Application::where('agent_id', $agentId)
                ->whereIn('service_id', $allServiceIds)
                ->where('status', ApplicationStatus::COMPLETED)
                ->whereBetween('completed_at', [$from, $to])
                ->selectRaw('service_id, COUNT(*) as total')
                ->groupBy('service_id')
                ->pluck('total', 'service_id');
        }

        return $counts;
    }

    protected function processGiftsIntoGroups(Collection $gifts, array $counts, array $periods, string $sessionLabel): array
    {
        $serviceGroups = [];

        foreach ($gifts as $gift) {
            $allConds = $gift->conditionGroups->flatMap->conditions;
            if ($allConds->isEmpty()) {
                continue;
            }

            $uniqueServices = $allConds->pluck('service_id')->unique();
            $isSingleService = $uniqueServices->count() === 1;

            $periodType = $gift->period_type;
            $periodCounts = $counts[$periodType] ?? collect();
            [$from, $to] = $periods[$periodType];
            $periodRange = $periodType === 'session'
                ? $sessionLabel
                : $from->format('j M Y').' – '.$to->format('j M Y');

            if ($isSingleService) {
                $minCount = $gift->conditionGroups
                    ->filter(fn ($group) => $group->conditions->isNotEmpty())
                    ->min(fn ($group) => $group->conditions->max('min_count'));

                $serviceGroups = $this->appendSingleServiceGift(
                    $serviceGroups, $gift, $uniqueServices->first(),
                    $allConds->first()->service->name ?? 'Unknown', $periodCounts, $minCount, $periodRange
                );
            } else {
                $serviceGroups = $this->appendMultiServiceGift(
                    $serviceGroups, $gift, $periodCounts, $periodRange
                );
            }
        }

        return $this->finalizeGroupStats($serviceGroups);
    }

    protected function appendSingleServiceGift(array $groups, Gift $gift, int $serviceId, string $serviceName, Collection $periodCounts, int $minCount, string $periodRange): array
    {
        $agentCount = (int) ($periodCounts->get($serviceId) ?? 0);
        $groupKey = $serviceId.'_'.$gift->period_type;

        if (! isset($groups[$groupKey])) {
            $groups[$groupKey] = [
                'type' => 'single',
                'service_id' => $serviceId,
                'service_name' => $serviceName,
                'period_type' => $gift->period_type,
                'period_label' => $this->periodLabel($gift->period_type),
                'period_range' => $periodRange,
                'agent_count' => $agentCount,
                'milestones' => [],
            ];
        }

        $banner = $gift->getFirstMedia('gift_banner');

        $groups[$groupKey]['milestones'][] = [
            'id' => $gift->id,
            'name' => $gift->name,
            'icon' => $gift->icon ?? '🎁',
            'image_url' => $banner?->getUrl(),
            'thumbnail_url' => $banner?->hasGeneratedConversion('milestone-icon') ? $banner->getUrl('milestone-icon') : null,
            'min_count' => $minCount,
            'unlocked' => $this->eligibilityService->isEligibleFromTotals($gift, $periodCounts),
            'needed' => max(0, $minCount - $agentCount),
        ];

        return $groups;
    }

    protected function appendMultiServiceGift(array $groups, Gift $gift, Collection $periodCounts, string $periodRange): array
    {
        $conditionGroups = $this->eligibilityService->qualificationOptions($gift)
            ->map(fn (Collection $option) => $option->map(function ($condition) use ($periodCounts) {
                $agentCount = (int) $periodCounts->get($condition->service_id, 0);

                return [
                    'service_id' => $condition->service_id,
                    'service_name' => $condition->service?->name ?? 'Unavailable service',
                    'min_count' => $condition->min_count,
                    'agent_count' => $agentCount,
                    'unlocked' => $agentCount >= $condition->min_count,
                    'needed' => max(0, $condition->min_count - $agentCount),
                ];
            })->values()->all())
            ->values();

        $closestOption = $conditionGroups->map(fn (array $conditions): array => [
            'target' => array_sum(array_column($conditions, 'min_count')),
            'needed' => array_sum(array_column($conditions, 'needed')),
        ])->sortBy('needed')->first();

        $banner = $gift->getFirstMedia('gift_banner');

        $milestone = [
            'id' => $gift->id,
            'name' => $gift->name,
            'icon' => $gift->icon ?? '🎁',
            'image_url' => $banner?->getUrl(),
            'thumbnail_url' => $banner?->hasGeneratedConversion('milestone-icon') ? $banner->getUrl('milestone-icon') : null,
            'min_count' => $closestOption['target'],
            'unlocked' => $this->eligibilityService->isEligibleFromTotals($gift, $periodCounts),
            'needed' => $closestOption['needed'],
            'condition_groups' => $conditionGroups->all(),
        ];

        $groups['multi_'.$gift->id] = [
            'type' => 'multi',
            'service_id' => null,
            'service_name' => 'Multi-service',
            'period_type' => $gift->period_type,
            'period_label' => $this->periodLabel($gift->period_type),
            'period_range' => $periodRange,
            'agent_count' => $closestOption['target'] - $closestOption['needed'],
            'next_milestone' => $milestone['unlocked'] ? null : $milestone,
            'milestones' => [$milestone],
        ];

        return $groups;
    }

    protected function finalizeGroupStats(array $groups): array
    {
        foreach ($groups as &$group) {
            usort($group['milestones'], fn ($a, $b) => $a['min_count'] <=> $b['min_count']);

            if ($group['type'] === 'single') {
                $max = collect($group['milestones'])->max('min_count');
                $group['max_threshold'] = $max;
                $group['progress_pct'] = $max > 0 ? min(100, round(($group['agent_count'] / $max) * 100)) : 100;
                $group['next_milestone'] = collect($group['milestones'])->firstWhere('unlocked', false);
                $group['unlocked_count'] = collect($group['milestones'])->where('unlocked', true)->count();
            }
        }

        return array_values($groups);
    }

    protected function sortGroups(array $groups): array
    {
        $order = ['monthly' => 0, 'quarterly' => 1, 'yearly' => 2];
        uasort($groups, fn ($a, $b) => ($order[$a['period_type']] ?? 9) <=> ($order[$b['period_type']] ?? 9));

        return $groups;
    }

    // =========================================================================
    // 3. UI TEXT FORMATTING HELPERS
    // =========================================================================

    protected function periodLabel(string $type): string
    {
        return match ($type) {
            'monthly' => 'This month',
            'quarterly' => 'This quarter',
            'yearly' => 'This year',
            'session' => 'This session',
            default => ucfirst($type),
        };
    }
}

<?php

namespace App\Http\Controllers\Admin;

use App\Enums\ApplicationStatus;
use App\Http\Controllers\Controller;
use App\Models\Application;
use App\Models\Gift;
use App\Models\User;
use App\Services\GiftEligibilityService;
use App\Services\GiftPeriodResolver;
use App\Services\SessionResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Yajra\DataTables\Facades\DataTables;

class GiftEligibilityController extends Controller
{
    public function __construct(
        private GiftEligibilityService $eligibility,
        private GiftPeriodResolver $periodResolver,
    ) {}

    public function hub(Request $request)
    {
        if (($request->ajax() || $request->expectsJson()) && $request->filled('gift_id')) {
            return $this->buildDatatable($request);
        }

        $selectedGift = $request->filled('gift_id') ? Gift::findOrFail($request->integer('gift_id')) : null;
        $gifts = Gift::query()
            ->where(fn ($query) => $query->where('is_active', true)->orWhere('id', $selectedGift?->id))
            ->with('conditionGroups.conditions.service', 'media')
            ->orderBy('name')->get();

        $giftsJson = $gifts->map(fn ($g) => [
            'id' => $g->id,
            'name' => $g->name,
            'description' => $g->description,
            'period_type' => $g->period_type,
            'is_active' => $g->is_active,
            'banner_url' => $g->hasMedia('gift_banner') ? $g->getFirstMediaUrl('gift_banner') : null,
            'conditionGroups' => $g->conditionGroups->map(fn ($grp) => [
                'conditions' => $grp->conditions->map(fn ($c) => [
                    'service_id' => $c->service_id,
                    'service_name' => $c->service?->name ?? '—',
                    'min_count' => $c->min_count,
                ])->values()->all(),
            ])->values()->all(),
        ])->keyBy('id')->toArray();

        $sessions = SessionResolver::all();
        $session = SessionResolver::active($request->get('session'));
        $referenceDate = $this->periodResolver->sessionReferenceDate($session);

        return view('admin.gifts.eligibility', [
            'gifts' => $gifts,
            'gift' => $selectedGift,
            'year' => $request->integer('year', $referenceDate->year),
            'quarter' => $request->integer('quarter', $referenceDate->quarter),
            'month' => $request->integer('month', $referenceDate->month),
            'session' => $session['label'],
            'currentDate' => now(),
            'sessions' => $sessions,
            'filter' => $request->get('filter', 'all'),
            'giftsJson' => $giftsJson,
        ]);
    }

    private function buildDatatable(Request $request): JsonResponse
    {
        [$query, $conditions, $submissions, $eligibleIds] = $this->filteredRoster($request);
        $eligibleTotal = (clone $query)->whereIn('id', array_keys($eligibleIds))->count();

        return DataTables::of($query)
            ->filter(static function (): void {})
            ->addColumn('eligible', fn (User $user): string => isset($eligibleIds[$user->id]) ? 'yes' : 'no')
            ->addColumn('counts', function (User $user) use ($conditions, $submissions): array {
                $totals = $submissions->get($user->id, collect())->pluck('total', 'service_id');

                return $conditions->mapWithKeys(fn ($targets, $serviceId): array => [$serviceId => [
                    'count' => (int) $totals->get($serviceId, 0),
                    'min_count' => $targets->min('min_count'),
                    'targets' => $targets->pluck('min_count')->unique()->sort()->values()->all(),
                ]])->all();
            })
            ->filterColumn('eligible', static function (): void {})
            ->with('eligible_total', $eligibleTotal)
            ->rawColumns([])
            ->toJson();
    }

    public function export(Request $request): StreamedResponse
    {
        [$query, $conditions, $submissions, $eligibleIds] = $this->filteredRoster($request);

        return response()->streamDownload(function () use ($query, $conditions, $submissions, $eligibleIds): void {
            $stream = fopen('php://output', 'w');
            fwrite($stream, "\xEF\xBB\xBF");

            $headings = $conditions->flatMap(function ($targets): array {
                $service = $targets->first()->service?->name ?? 'Unavailable service';

                return [$this->csvText($service.' completed'), $this->csvText($service.' targets')];
            });
            fputcsv($stream, ['Agent', 'Code', ...$headings, 'Status'], escape: '');

            $targetsByService = $conditions->map(fn ($targets): string => $targets->pluck('min_count')->unique()->sort()->implode(' or '));
            foreach ($query->orderBy('name')->orderBy('id')->cursor() as $agent) {
                $totals = $submissions->get($agent->id, collect())->pluck('total', 'service_id');
                $counts = $targetsByService->flatMap(fn (string $targets, $serviceId): array => [(int) $totals->get($serviceId, 0), $targets]);

                fputcsv($stream, [
                    $this->csvText($agent->name),
                    $this->csvText($agent->agent_code ?? ''),
                    ...$counts,
                    isset($eligibleIds[$agent->id]) ? 'Eligible' : 'Not Eligible',
                ], escape: '');
            }

            fclose($stream);
        }, 'gift-eligibility-'.$request->integer('gift_id').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    private function filteredRoster(Request $request): array
    {
        $filters = $request->validate([
            'gift_id' => ['required', 'integer', 'min:1'],
            'year' => ['nullable', 'integer', 'between:2020,2099'],
            'quarter' => ['nullable', 'integer', 'between:1,4'],
            'month' => ['nullable', 'integer', 'between:1,12'],
            'session' => ['nullable', 'string', 'max:20'],
            'filter' => ['nullable', 'in:all,eligible,ineligible'],
            'search.value' => ['nullable', 'string', 'max:255'],
        ]);

        $gift = Gift::with('conditionGroups.conditions.service')->findOrFail($filters['gift_id']);
        [$from, $to] = $this->periodResolver->resolveInSession(
            $gift->period_type,
            SessionResolver::active($filters['session'] ?? null),
            $request->filled('year') ? (int) $filters['year'] : null,
            $request->filled('quarter') ? (int) $filters['quarter'] : null,
            $request->filled('month') ? (int) $filters['month'] : null,
        );

        $conditions = $this->eligibility->qualificationOptions($gift)->collapse()->groupBy('service_id');
        $primaryAgents = User::where('role', 'AGENT')->where('is_active', true)->whereNull('parent_id');
        $submissions = Application::query()
            ->whereIn('agent_id', (clone $primaryAgents)->select('id'))
            ->whereIn('service_id', $conditions->keys())
            ->where('status', ApplicationStatus::COMPLETED)
            ->whereBetween('completed_at', [$from, $to])
            ->selectRaw('agent_id, service_id, COUNT(*) as total')
            ->groupBy('agent_id', 'service_id')
            ->get()
            ->groupBy('agent_id');

        $eligibleIds = $submissions->filter(fn ($rows): bool => $this->eligibility
            ->isEligibleFromTotals($gift, $rows->pluck('total', 'service_id')))->map(fn (): bool => true)->all();

        $status = $filters['filter'] ?? 'all';
        if (! isset($filters['filter'])) {
            $status = match (collect($request->input('columns', []))->firstWhere('data', 'eligible')['search']['value'] ?? null) {
                'yes' => 'eligible',
                'no' => 'ineligible',
                default => 'all',
            };
        }

        $query = $primaryAgents->select(['id', 'name', 'agent_code']);
        if ($status === 'eligible') {
            $query->whereIn('id', array_keys($eligibleIds));
        } elseif ($status === 'ineligible') {
            $query->whereNotIn('id', array_keys($eligibleIds));
        }

        $search = trim($filters['search']['value'] ?? '');
        if ($search !== '') {
            $pattern = '%'.addcslashes($search, '\\%_').'%';
            $query->where(fn ($query) => $query->whereLike('name', $pattern)->orWhereLike('agent_code', $pattern));
        }

        return [$query, $conditions, $submissions, $eligibleIds];
    }

    private function csvText(string $value): string
    {
        return preg_match('/^(?:[\t\r\n]|\s*[=+\-@])/u', $value) ? "'".$value : $value;
    }

    public function index(Request $request, Gift $gift)
    {
        return redirect()->route('admin.gifts.eligibility.hub', array_merge(
            ['gift_id' => $gift->id],
            $request->only('year', 'quarter', 'month', 'session', 'filter')
        ));
    }
}

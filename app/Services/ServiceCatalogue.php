<?php

namespace App\Services;

use App\Models\Service;
use App\Models\SubAgentServicePricing;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Str;

class ServiceCatalogue
{
    private const PER_PAGE = 12;

    public const INCOME_PATHS = [
        'salary' => ['Salaried income', 'has_salary'],
        'form-16' => ['Assisted Form 16 filing', 'has_salary'],
        'gains' => ['Capital gains', 'has_capital_gains'],
        'freelance' => ['Freelancers', 'has_business'],
        'futures' => ['Futures and options', 'has_business'],
        'investor' => ['Investors and traders', null],
        'solo' => ['Solopreneur ITR', 'has_business'],
    ];

    public const CATEGORIES = [
        'tax' => ['Income tax', 'file-invoice-dollar', ['itr-filing', 'updated-return', 'notice-assistance', 'tax-planning', 'huf-setup', 'tds-statements', 'nri-advisory', 'nri-return']],
        'gst' => ['GST', 'receipt', ['gst-registration', 'gst-return-filing', 'gst-annual-package', 'gst-consultation']],
        'business' => ['Business', 'briefcase', ['foreign-company', 'fpo-registration', 'partnership-firm-registration', 'private-limited-company-registration', 'llp-registration', 'opc-registration', 'msme-udyam-registration', 'brn-rajasthan', 'startup-recognition', 'sole-proprietorship', 'project-financing', 'legal-secretarial', 'xbrl-filing', 'roc-compliance']],
        'licences' => ['Licences & IP', 'certificate', ['iso-readiness', 'rera-registration', 'patent-assistance', 'trademark-registration', 'iec-application', 'food-licence', 'shop-act', 'design-protection', 'copyright-filing']],
        'ngo' => ['NGO & trusts', 'hand-holding-heart', ['fcra-support', 'section-8-closure', 'section-8-company', 'ngo-trust-registration', 'darpan-profile', 'ngo-tax-approvals', 'csr-support']],
        'audit' => ['Audits', 'clipboard-check', ['ngo-audit', 'bank-audit', 'tax-audit', 'gst-audit', 'statutory-audit', 'stock-audit']],
        'tools' => ['Tools', 'calculator', ['balance-sheet', 'project-report']],
    ];

    public const TYPES = ['application' => 'Applications', 'quote' => 'Specialist quotes', 'tool' => 'Online tools'];

    public const FEES = ['low' => 'Under ₹1,000', 'mid' => '₹1,000 – ₹4,999', 'high' => '₹5,000 and above'];

    public const SORTS = ['name' => 'Name A–Z', 'lowest' => 'Lowest fee', 'highest' => 'Highest fee'];

    public function __construct(private ServiceTeamRates $teams) {}

    /**
     * @param  array<int, array<string, mixed>>  $published
     * @param  array<int, string>  $specialists
     * @param  array<string, string>  $filters
     */
    public function page(array $published, array $specialists, User $agent, array $filters): LengthAwarePaginator
    {
        $items = Service::query()->whereIn('id', array_keys($published + $specialists))
            ->when(! isset($filters['catalogue']), fn ($query) => $query->orWhere('active', true))
            ->orderBy('sort_order')->orderBy('name')->get(['id', 'slug', 'name', 'description', 'price']);

        $search = $filters['q'] ?? '';
        $terms = preg_match('/^[a-z]{1,2}$/iD', $search) ? [strtolower($search)] : $this->tokens($search);
        $catalogue = config('service_catalogue');
        foreach ($items as $item) {
            $slug = str_replace('_', '-', Str::after($item->slug, ServiceRateCard::PREFIX));
            $item->category = $this->category($slug);
            $item->kind = isset($specialists[$item->id]) ? 'quote' : ($item->category === 'tools' ? 'tool' : 'application');
            [$description, $aliases] = $catalogue[$slug] ?? [$item->description ?: 'Get assistance with '.$item->name.'.', ''];
            $item->description = $description;
            if ($terms) {
                $item->score = $this->score($terms, $item->name, "$aliases $slug $description ".$item->category);
            }
        }

        if (isset($filters['q'])) {
            $items = $items->where('score', '>', 0)->sortByDesc('score');
        }
        if (isset($filters['category'])) {
            $items = $items->where('category', $filters['category']);
        }
        if (isset($filters['type'])) {
            $items = $items->where('kind', $filters['type']);
        }

        $sort = $filters['sort'] ?? null;
        $needsFees = isset($filters['fee']) || in_array($sort, ['lowest', 'highest'], true);
        if ($needsFees) {
            $this->applyPrices($items, $published, $agent);
        }
        if (isset($filters['fee'])) {
            $items = $items->filter(fn (Service $item): bool => $item->kind !== 'quote' && $item->price > 0 && match ($filters['fee']) {
                'low' => $item->price < 1000,
                'mid' => $item->price >= 1000 && $item->price < 5000,
                'high' => $item->price >= 5000,
            });
        }
        if ($sort === 'name') {
            $items = $items->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE);
        } elseif (in_array($sort, ['lowest', 'highest'], true)) {
            $items = $items->sortBy(function (Service $item) use ($sort): float {
                if ($item->kind === 'quote' || $item->price <= 0) {
                    return INF;
                }

                return $sort === 'highest' ? -$item->price : (float) $item->price;
            });
        }

        $page = min(LengthAwarePaginator::resolveCurrentPage(), max(1, (int) ceil($items->count() / self::PER_PAGE)));
        $visible = $items->forPage($page, self::PER_PAGE)->values();
        if (! $needsFees) {
            $this->applyPrices($visible, $published, $agent);
        }

        return (new LengthAwarePaginator($visible, $items->count(), self::PER_PAGE, $page, ['path' => route('services.index')]))->appends($filters);
    }

    private function category(string $slug): string
    {
        foreach (self::CATEGORIES as $key => [, , $slugs]) {
            if (in_array($slug, $slugs, true)) {
                return $key;
            }
        }

        return 'other';
    }

    /**
     * @param  Collection<int, Service>  $items
     * @param  array<int, array<string, mixed>>  $published
     */
    private function applyPrices(Collection $items, array $published, User $agent): void
    {
        $legacy = $items->reject(fn (Service $item): bool => isset($published[$item->id]) || $item->kind === 'quote');
        $overrides = [];
        if ($agent->isSubAgent() && $legacy->isNotEmpty()) {
            // The direct parent's individual rule takes precedence over their team default.
            $overrides = SubAgentServicePricing::query()
                ->where('parent_agent_id', $agent->effectiveParentId())
                ->whereIn('service_id', $legacy->modelKeys())
                ->where(fn ($query) => $query->where('sub_agent_id', $agent->id)->orWhereNull('sub_agent_id'))
                ->orderByRaw('sub_agent_id IS NULL ASC')
                ->get(['service_id', 'price'])->unique('service_id')->pluck('price', 'service_id')->all();
        }
        $startingFees = $this->teams->startingFees(array_intersect_key($published, array_flip($items->modelKeys())), $agent);
        foreach ($items as $item) {
            if (isset($startingFees[$item->id])) {
                $item->price = $startingFees[$item->id];
                $item->has_tiers = true;
            } elseif (isset($overrides[$item->id])) {
                $item->price = $overrides[$item->id];
            } else {
                $item->has_tiers = in_array($item->slug, ['itr-filing', 'gst-return-filing', 'gst-annual-package'], true);
            }
        }
    }

    /** @return list<string> */
    private function tokens(string $text): array
    {
        $text = preg_replace_callback('/\b(?:[a-z]\.){2,}[a-z]?/i', fn (array $match): string => str_replace('.', '', $match[0]), $text);
        $text = preg_replace('/\b(register|registering|registrations)\b/i', 'registration', $text);
        $words = preg_split('/[^\p{L}\p{M}\p{N}]+/u', mb_strtolower($text), flags: PREG_SPLIT_NO_EMPTY);

        return array_values(array_diff(array_unique($words), explode(' ', 'a an and the i my me please want need open opening start starting how do can for to get apply in is of with on help service services ka ki ke hai karna banana chahiye mujhe mera meri मुझे के लिए चाहिए')));
    }

    /** @param list<string> $terms */
    private function score(array $terms, string $name, string $keywords): int
    {
        $title = $this->tokens($name);
        $words = array_unique([...$title, ...$this->tokens($keywords)]);
        $score = 0;
        $hits = 0;
        foreach ($terms as $term) {
            $best = in_array($term, $title, true) ? 10 : 0;
            foreach ($words as $word) {
                if ($term === $word) {
                    $best = max($best, 7);
                } elseif (str_starts_with($word, $term) && (mb_strlen($term) >= 3 || in_array($word, $title, true))) {
                    $best = max($best, 5);
                } elseif (strlen($term) >= 4 && ctype_alnum($term) && abs(strlen($word) - strlen($term)) <= 2
                    && levenshtein($term, $word) <= (strlen($term) >= 7 ? 2 : 1)) {
                    $best = max($best, 3);
                }
            }
            $score += $best;
            $hits += (int) ($best > 0);
        }

        return $hits >= ceil(count($terms) * 0.6) ? $score : 0;
    }
}

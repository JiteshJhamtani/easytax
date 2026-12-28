<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ServiceTeamRates
{
    public function __construct(private GovernmentFees $charges) {}

    /** @param array<int, array<string, mixed>> $cards
     * @return array<int, float>
     */
    public function startingFees(array $cards, User $agent): array
    {
        if (! $cards) {
            return [];
        }
        $context = $this->context($agent, array_column($cards, 'slug'));
        $prices = [];
        foreach ($cards as $id => $card) {
            $fees = [];
            foreach ($card['rates'] as $key => $row) {
                $fees[] = $this->calculate($card, $key, $context)['fee'] + $this->charges->minimumPaise($card, $key);
            }
            $prices[$id] = min($fees) / 100;
        }

        return $prices;
    }

    /** @param array<string, mixed> $card
     * @return array{fee:int,commission:int,margins:list<array<string,int>>}
     */
    public function resolve(array $card, string $key, User $agent): array
    {
        return $this->calculate($card, $key, $this->context($agent, [$card['slug']]));
    }

    /** @param list<string> $slugs
     * @return array{chain:list<int>,rules:array<string,object>}
     */
    private function context(User $user, array $slugs, bool $editor = false): array
    {
        $chain = $user->isSubAgent() ? AgentLineageService::getAncestorIds($user) : [];
        if ($user->isSubAgent() && end($chain) !== $user->parent_id) {
            throw ValidationException::withMessages(['rate' => 'Review the agent hierarchy before pricing this order.']);
        }
        $parents = $editor ? [...$chain, $user->id] : $chain;
        $chain[] = $user->id;
        $rules = [];
        if ($parents) {
            $rows = DB::table('service_team_rates')->whereIn('slug', $slugs)
                ->whereIn('parent_id', $parents)->whereIn('target_id', $chain)->get();
            foreach ($rows as $row) {
                $rules["$row->slug:$row->version:$row->tier:$row->parent_id:$row->target_id"] = $row;
            }
        }

        return compact('chain', 'rules');
    }

    /** @param array<string,mixed> $card
     * @param  array{chain:list<int>,rules:array<string,object>}  $context
     * @return array{fee:int,commission:int,margins:list<array<string,int>>}
     */
    private function calculate(array $card, string $tier, array $context): array
    {
        $row = $card['rates'][$tier];
        $fee = $row['fee_paise'];
        $commission = $row['commission_paise'];
        $margins = [];
        $prefix = $card['slug'].':'.$card['version'].':'.$tier;
        $chain = $context['chain'];
        for ($i = 1; $i < count($chain); $i++) {
            $parent = $chain[$i - 1];
            $target = $chain[$i];
            $cost = $fee - $commission;
            // The parent's own ID represents the agency default. A direct member takes priority.
            foreach ([$target, $parent] as $id) {
                $rule = $context['rules']["$prefix:$parent:$id"] ?? null;
                if (! $rule || $rule->fee_paise - $rule->commission_paise < $cost) {
                    continue;
                }
                $fee = $rule->fee_paise;
                $commission = $rule->commission_paise;
                if ($fee - $commission > $cost) {
                    $margins[] = ['agent_id' => $parent, 'tier_level' => count($chain) - $i, 'paise' => $fee - $commission - $cost];
                }
                break;
            }
        }

        return compact('fee', 'commission', 'margins');
    }

    /** @param array<int, array<string,mixed>> $cards
     * @return array<string, array<string,mixed>>
     */
    public function editor(array $cards, User $parent, ?int $member): array
    {
        if (! $cards) {
            return [];
        }
        $slugs = array_column($cards, 'slug');
        $context = $this->context($parent, $slugs, true);
        $target = $member ?? $parent->id;
        $custom = DB::table('service_team_rates')->where('parent_id', $parent->id)
            ->where('target_id', $target)->whereIn('slug', $slugs)->get()
            ->keyBy(fn (object $rule): string => "$rule->slug:$rule->version:$rule->tier");
        $forms = [];
        foreach ($cards as $card) {
            $slug = $card['slug'];
            $version = $card['version'];
            $tiers = [];
            foreach ($card['rates'] as $key => $row) {
                $own = $this->calculate($card, $key, $context);
                $cost = $own['fee'] - $own['commission'];
                $rule = $custom->get("$slug:$version:$key");
                $default = $member ? ($context['rules']["$slug:$version:$key:$parent->id:$parent->id"] ?? null) : null;
                $inherited = $default && $default->fee_paise - $default->commission_paise >= $cost
                    ? ['fee' => $default->fee_paise, 'commission' => $default->commission_paise] : $own;
                $tiers[$key] = [
                    'label' => $row['label'], 'cost' => $cost, 'fee' => $rule?->fee_paise,
                    'commission' => $rule?->commission_paise, 'inherited' => $inherited,
                ];
            }
            $forms[$slug] = ['name' => $card['definition']['name'], 'version' => $version, 'tiers' => $tiers];
        }

        return $forms;
    }

    /** @param array<string,mixed> $data */
    public function save(User $parent, string $slug, array $data): void
    {
        DB::transaction(function () use ($parent, $slug, $data): void {
            $json = DB::table('service_rate_cards')->where('slug', $slug)->lockForUpdate()->value('published');
            abort_unless($json, 404);
            $card = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
            if ($card['version'] !== (int) $data['version'] || array_diff_key($data['rates'], $card['rates'])) {
                throw ValidationException::withMessages(['rates' => 'Service tiers changed. Refresh before setting team prices.']);
            }
            $context = $this->context($parent, [$slug]);
            $target = (int) ($data['sub_agent_id'] ?? $parent->id);
            foreach ($data['rates'] as $key => $input) {
                $match = ['parent_id' => $parent->id, 'target_id' => $target, 'slug' => $slug, 'tier' => $key];
                if ($input['fee'] === null && $input['commission'] === null) {
                    DB::table('service_team_rates')->where($match)->delete();

                    continue;
                }
                $base = $this->calculate($card, $key, $context);
                $fee = (int) round($input['fee'] * 100);
                $commission = (int) round($input['commission'] * 100);
                if ($fee - $commission < $base['fee'] - $base['commission']) {
                    throw ValidationException::withMessages(["rates.$key.fee" => $card['rates'][$key]['label'].' must cover your cost.']);
                }
                DB::table('service_team_rates')->upsert([$match + ['version' => $card['version'], 'fee_paise' => $fee,
                    'commission_paise' => $commission, 'created_at' => now(), 'updated_at' => now()]],
                    array_keys($match), ['version', 'fee_paise', 'commission_paise', 'updated_at']);
            }
        });
    }
}

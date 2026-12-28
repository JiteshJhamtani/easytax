<?php

namespace App\Services;

use App\Models\Service;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class ServiceRateCard
{
    public const PREFIX = 'catalog-';

    public function __construct(private ServicePreview $preview, private ServiceTeamRates $teams, private GovernmentFees $charges) {}

    /** @return array<string, array<string, mixed>> */
    public function defaults(string $slug): array
    {
        $definition = $this->preview->definition($slug);
        $rows = [];
        foreach ($definition['bands'] ?? [] as $index => $band) {
            $rows['band_'.$index] = $band;
        }
        foreach ($definition['fees'] ?? [] as $key => $fee) {
            $rows[$key] = ['fee' => $fee, 'label' => $definition['pricing'][$definition['driver']]['options'][$key]];
        }

        return $rows;
    }

    /** @return array{revision:int, rates:array, published:?array, available:bool} */
    public function editor(string $slug): array
    {
        $available = Schema::hasTable('service_rate_cards');
        $record = $available ? DB::table('service_rate_cards')->where('slug', $slug)->first() : null;
        $rows = $this->defaults($slug);
        $draft = json_decode($record->draft ?? '[]', true, flags: JSON_THROW_ON_ERROR);
        foreach ($draft as $key => $values) {
            if (isset($rows[$key])) {
                $rows[$key] = $values + $rows[$key];
            }
        }

        return [
            'revision' => (int) ($record->revision ?? 0),
            'rates' => $rows,
            'published' => json_decode($record->published ?? 'null', true, flags: JSON_THROW_ON_ERROR),
            'available' => $available,
            'official' => ($draft['_official'] ?? []) + $this->charges->defaults($slug),
        ];
    }

    /** @param array<string, mixed> $data */
    public function save(string $slug, ?User $admin, array $data): void
    {
        $definition = $this->preview->definition($slug);
        $publish = $data['operation'] === 'publish';
        if ($publish && ($definition['review'] || empty($definition['driver']))) {
            throw ValidationException::withMessages(['rates' => 'Specialist services require case approval and cannot use automatic checkout.']);
        }

        DB::transaction(function () use ($slug, $definition, $data, $admin, $publish): void {
            $cards = DB::table('service_rate_cards')->where('slug', $slug);
            $cards->insertOrIgnore(['slug' => $slug, 'created_at' => now()]);
            $record = $cards->lockForUpdate()->firstOrFail();
            if ((int) $record->revision !== (int) $data['revision']) {
                throw ValidationException::withMessages(['rates' => 'Rates changed. Reload the page before editing.']);
            }
            $changes = ['revision' => $record->revision + 1, 'updated_by' => $admin?->id, 'updated_at' => now()];
            if ($data['operation'] === 'withdraw') {
                $cards->update($changes + ['published' => null]);

                return;
            }
            $rows = $this->normalise($slug, $data['rates']);
            $draft = json_decode($record->draft ?? '[]', true, flags: JSON_THROW_ON_ERROR);
            $official = ($data['official'] ?? $draft['_official'] ?? []) + $this->charges->defaults($slug);
            $changes['draft'] = json_encode($rows + ['_official' => $official], JSON_THROW_ON_ERROR);
            if ($publish) {
                $serviceSlug = self::PREFIX.$slug;
                $service = Service::where('slug', $serviceSlug)->lockForUpdate()->first();
                if ($record->service_id === null) {
                    if ($service || config("service_forms.$serviceSlug") !== null) {
                        throw ValidationException::withMessages(['rates' => 'This service key is already in use.']);
                    }
                    // Inactive in the shared catalogue. Only the publishing dashboard resolves the local rate card.
                    $service = Service::create([
                        'slug' => $serviceSlug, 'name' => $definition['name'], 'description' => $definition['group'],
                        'active' => false, 'sort_order' => 1000, 'price' => min(array_column($rows, 'fee')),
                        'commission_type' => 'flat', 'commission_value' => 0,
                        'primary_data_field' => 'applicant_name', 'applicant_email_field' => 'email',
                    ]);
                }
                abort_unless($service && ! $service->active && (! $record->service_id || $record->service_id === $service->id), 409);
                $changes['service_id'] = $service->id;
                $changes['published'] = json_encode([
                    'version' => $changes['revision'], 'approved_by' => $admin?->id, 'source' => $admin ? 'admin' : 'standard-service-command', 'approved_at' => now()->toIso8601String(),
                    'slug' => $slug, 'official' => $official, 'rates' => $rows, 'definition' => $this->withRates($definition, $rows),
                    'schema' => $this->preview->schema($slug),
                ], JSON_THROW_ON_ERROR);
            }
            $cards->update($changes);
        });
    }

    /**
     * @param  array<string, array<string, mixed>>  $rates
     * @return array<string, array<string, mixed>>
     */
    private function normalise(string $slug, array $rates): array
    {
        $rows = [];
        $limit = 0;
        foreach ($this->defaults($slug) as $key => $default) {
            $row = $rates[$key];
            $lower = $limit + 1;
            if (isset($default['through'])) {
                $row['through'] = (int) $row['through'];
                if ($row['through'] <= $limit || ($slug === 'food-licence' && $row['through'] !== $default['through'])) {
                    throw ValidationException::withMessages(["rates.$key.through" => 'Use increasing limits and keep regulated thresholds unchanged.']);
                }
                $limit = $row['through'];
            } else {
                unset($row['through']);
            }

            if ($slug === 'tds-statements') {
                $default['label'] = isset($row['through']) ? "{$lower}–{$row['through']} payees" : "$lower or more payees";
            }
            $price = (int) round($row['fee'] * 100);
            $value = $row['commission'] ?? null;
            $commission = $row['type'] === 'percentage'
                ? intdiv($price * (int) round(min(100, (float) $value) * 100) + 5000, 10000)
                : (int) round((float) $value * 100);
            if ($price - $commission < 100) {
                throw ValidationException::withMessages(["rates.$key.fee" => 'Keep agent payable at least ₹1.']);
            }
            $rows[$key] = $row + [
                'label' => $default['label'], 'fee_paise' => $price, 'commission_paise' => $commission,
            ];
        }

        return $rows;
    }

    /**
     * @param  array<string, mixed>  $definition
     * @param  array<string, array<string, mixed>>  $rows
     * @return array<string, mixed>
     */
    public function withRates(array $definition, array $rows): array
    {
        foreach ($definition['bands'] ?? [] as $index => $band) {
            $row = $rows['band_'.$index];
            $definition['bands'][$index]['label'] = $row['label'];
            $definition['bands'][$index]['through'] = $row['through'] ?? null;
            $definition['bands'][$index]['fee'] = $row['fee'] + 0;
        }
        foreach ($definition['fees'] ?? [] as $key => $fee) {
            $definition['fees'][$key] = $rows[$key]['fee'] + 0;
        }

        return $definition;
    }

    /** @return array<string, mixed> */
    public function snapshot(int $applicationId): array
    {
        $quote = DB::table('application_rate_snapshots')->where('application_id', $applicationId)->value('quote');
        abort_unless($quote, 404);

        return json_decode($quote, true, flags: JSON_THROW_ON_ERROR);
    }

    /** @param array<string, mixed> $card */
    public function startingFee(array $card, User $agent): float
    {
        return $this->teams->startingFees([$card], $agent)[0];
    }

    /** @return array<int, array<string, mixed>> */
    public function published(?string $slug = null): array
    {
        if (! Schema::hasTable('service_rate_cards')) {
            return [];
        }

        return DB::table('service_rate_cards')->whereNotNull('published')
            ->when($slug !== null, fn ($query) => $query->where('slug', $slug))
            ->pluck('published', 'service_id')
            ->map(fn (string $json): array => $this->charges->prepare(json_decode($json, true, flags: JSON_THROW_ON_ERROR), $this->preview))->all();
    }

    /**
     * @param  array<string, mixed>  $card
     * @param  array<string, string|int|null>  $answers
     * @return array<string, mixed>
     */
    public function quote(array $card, array $answers, User $agent): array
    {
        $result = $this->preview->resolve($card['definition'], $answers);
        if ($result['status'] !== 'estimate') {
            throw ValidationException::withMessages(['rate' => $result['reason']]);
        }
        $row = $card['rates'][$result['key']];
        $sub = $agent->isSubAgent();
        $resolved = $this->teams->resolve($card, $result['key'], $agent);
        $fee = $resolved['fee'];
        $commission = $resolved['commission'];
        $minimum = $row['fee_paise'] - $row['commission_paise'];
        $charges = $this->charges->calculate($card, $result['key'], $answers);
        $total = $fee + $charges['government'] + $charges['portal_tax'];

        return [
            'slug' => $card['slug'], 'version' => $card['version'], 'key' => $result['key'], 'reason' => $result['reason'],
            ...$charges, 'fee' => $fee, 'total' => $total, 'commission' => $commission, 'payable' => $total - $commission,
            'base' => $row['fee_paise'], 'base_commission' => $row['commission_paise'],
            'minimum' => $minimum, 'margin' => $fee - $commission - $minimum,
            'margins' => $resolved['margins'], 'parent_id' => $sub ? $agent->effectiveParentId() : null,
        ];
    }
}

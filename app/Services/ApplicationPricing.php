<?php

namespace App\Services;

use App\Models\Service;

class ApplicationPricing
{
    public const HIGHER_BILL_BAND = 15;

    private const FIELDS = [
        'itr-filing' => [
            'itr_type' => 'itr_year_1',
            'user_type' => 'type_user',
            'itr_salary' => 'has_salary',
            'itr_business' => 'has_business',
            'turnover' => 'turnover',
            'itr_capital_gains' => 'has_capital_gains',
        ],
        'gst-return-filing' => [
            'gst_type' => 'gst_type',
            'turnover' => 'annual_turnover_range',
            'frequency' => 'frequency_of_return',
            'plan' => 'plan',
        ],
        'gst-annual-package' => ['turnover' => 'turnover'],
    ];

    /**
     * Use the same ordered conditions for the agent preview and checkout.
     *
     * @return list<array{when: array<string, string>, price: float, commission: float}>
     */
    public static function rules(Service $service): array
    {
        $fields = self::FIELDS[$service->slug] ?? [];
        if ($fields === []) {
            return [];
        }

        $rules = [];
        foreach ($service->pricingRules->sortBy('id') as $row) {
            $conditions = [];
            foreach ($fields as $column => $name) {
                $value = strtolower(trim((string) $row->{$column}));
                if ($value !== '' && $value !== 'any') {
                    $conditions[$name] = $value;
                }
            }

            $rules[] = [
                'when' => $conditions,
                'price' => (float) $row->base_price,
                'commission' => (float) $row->commission_amount,
            ];
        }

        usort($rules, static function (array $left, array $right) use ($service): int {
            if ($service->slug === 'itr-filing' && $left['price'] !== $right['price']) {
                return $right['price'] <=> $left['price'];
            }

            $rightIsGstr4 = ($right['when']['frequency_of_return'] ?? '') === 'annual_gstr4';
            $leftIsGstr4 = ($left['when']['frequency_of_return'] ?? '') === 'annual_gstr4';

            return ($rightIsGstr4 <=> $leftIsGstr4) ?: (count($right['when']) <=> count($left['when']));
        });

        if ($service->slug === 'gst-return-filing') {
            // Older admin matrices store both annual return types under "annual".
            foreach ($rules as $index => $rule) {
                if (($rule['when']['gst_type'] ?? '') === 'composition'
                    && ($rule['when']['frequency_of_return'] ?? '') === 'annual') {
                    $rules[$index]['when']['frequency_of_return'] = 'annual_gstr4';
                }
            }
        }

        return $rules;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{price: float, commission: float}
     */
    public static function quote(Service $service, array $data): array
    {
        foreach (self::rules($service) as $rule) {
            foreach ($rule['when'] as $name => $value) {
                if (($data[$name] ?? null) !== $value) {
                    continue 2;
                }
            }

            return ['price' => $rule['price'], 'commission' => $rule['commission']];
        }

        $price = (float) $service->price;

        return ['price' => $price, 'commission' => $service->calculateCommission($price)];
    }
}

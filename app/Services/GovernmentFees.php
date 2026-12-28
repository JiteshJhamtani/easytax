<?php

namespace App\Services;

use Illuminate\Validation\ValidationException;

class GovernmentFees
{
    /** @return array<string,int> */
    public function defaults(string $slug): array
    {
        return array_map(fn (array $rate): int => $rate[1], config("government_fees.$slug.rates", []));
    }

    /** @param array<string,mixed> $card
     * @return array<string,mixed>
     */
    public function prepare(array $card, ServicePreview $preview): array
    {
        $slug = $card['slug'];
        $card['official'] = ($card['official'] ?? []) + $this->defaults($slug);
        $card['schema'] = ServiceDetails::add($slug, $card['schema']);
        $fields = config("government_fees.$slug.fields", []);
        if ($fields) {
            $card['definition']['pricing'] += $fields;
            $card['schema']['sections']['scope']['fields'] = [
                ...$card['schema']['sections']['scope']['fields'], ...$preview->section('Filing details', $fields)['fields'],
            ];
            foreach (['details', 'delivery'] as $section) {
                if (isset($card['schema']['sections'][$section])) {
                    $card['schema']['sections'][$section]['fields'] = array_values(array_filter(
                        $card['schema']['sections'][$section]['fields'], fn (array $field): bool => ! isset($fields[$field['name']])
                    ));
                }
            }
        }

        return $card;
    }

    /** @param array<string,mixed> $card */
    public function minimumPaise(array $card, string $tier): int
    {
        $rates = $card['official'];
        $amount = match ($card['slug']) {
            'iec-application' => $rates['new'],
            'design-protection' => min($rates) * ($tier === 'multiple' ? 2 : 1),
            'food-licence' => match ($tier) {
                'band_0' => $rates['registration'],
                'band_1' => min($rates['service'], $rates['small'], $rates['large']),
                'band_2' => $rates['central'] + $rates['central_tax'],
            },
            'copyright-filing' => match ($tier) {
                'standard' => $rates['ordinary'], 'software' => min($rates), 'hearing' => 0,
            },
            'shop-act' => $tier === 'labour' ? 0 : min($rates),
            'sole-proprietorship' => $tier === 'filings' ? min($rates) : 0,
            'huf-setup' => $tier === 'deed' ? 0 : min($rates),
            'xbrl-filing' => min($rates),
            'roc-compliance' => match ($tier) {
                'event' => min($rates), 'annual' => 2 * min($rates), 'retainer' => 0,
            },
            default => 0,
        };

        return (int) round($amount * 100);
    }

    /** @param array<string,mixed> $card
     * @param  array<string,mixed>  $answers
     * @return array{government:int,portal_tax:int,charge_label:string}
     */
    public function calculate(array $card, string $tier, array $answers): array
    {
        $rates = $card['official'];
        $slug = $card['slug'];
        $count = 1;
        $tax = 0;
        $key = null;
        $review = fn (): never => throw ValidationException::withMessages([
            'rate' => 'This scope needs a fee check. Confirm the work and filing category with EasyTax before paying.',
        ]);
        foreach (config("government_fees.$slug.fields", []) as $name => $field) {
            if (FormSchema::visible($field, $answers) && ! isset($answers[$name])) {
                $review();
            }
        }
        switch ($slug) {
            case 'iec-application':
                $key = 'new';
                break;
            case 'design-protection':
                $count = (int) $answers['class_count'];
                if ($count < 1 || $count > 20 || ($tier === 'multiple') !== ($count > 1)) {
                    throw ValidationException::withMessages(['rate' => 'Use one application for a single design or select Multiple classes for 2–20 applications. Contact EasyTax for larger batches.']);
                }
                $key = $answers['applicant'];
                break;
            case 'copyright-filing':
                $key = match ([$tier, $answers['category']]) {
                    ['standard', 'ordinary'],['software', 'software'] => 'ordinary',
                    ['software', 'commercial'] => 'commercial',
                    ['hearing', 'support'] => null,
                    default => $review(),
                };
                break;
            case 'food-licence':
                if ($answers['food_category'] === 'other') {
                    $review();
                }
                $key = match ($tier) {
                    'band_0' => 'registration','band_1' => $answers['food_category'],'band_2' => 'central',
                    default => $review(),
                };
                if ($key === 'central') {
                    $tax = (int) round($rates['central_tax'] * 100);
                }
                break;
            case 'shop-act':
            case 'sole-proprietorship':
                $advice = $slug === 'shop-act' ? $tier === 'labour' : $tier !== 'filings';
                $mode = $slug === 'shop-act' ? $answers['shop_timing'] : $answers['shop_scope'];
                if ($advice && in_array($mode, ['advice', 'none'], true)) {
                    break;
                }
                if ($advice || $mode !== 'regular') {
                    $review();
                }
                $staff = (int) $answers['employee_count'];
                $key = match (true) {
                    $staff <= 10 => 'small',$staff <= 50 => 'medium',$staff <= 100 => 'large', default => 'largest',
                };
                break;
            case 'huf-setup':
                if ($tier === 'deed' && $answers['pan_mode'] === 'deed') {
                    break;
                }
                if ($tier === 'deed' || $answers['has_pan'] === 'yes') {
                    $review();
                }
                $key = $answers['pan_mode'];
                break;
            case 'xbrl-filing':
            case 'roc-compliance':
                if ($slug === 'roc-compliance') {
                    if ($tier === 'retainer' && $answers['entity'] === 'advice') {
                        break;
                    }
                    $count = match ([$tier, $answers['entity']]) {
                        ['event', 'single'] => 1,['annual', 'pair'],['retainer', 'pair'] => 2,
                        default => $review(),
                    };
                } elseif ($answers['status'] !== 'current') {
                    $review();
                }
                $capital = (int) $answers['capital'];
                $key = match (true) {
                    $capital < 100000 => 'low',$capital < 500000 => 'one',$capital < 2500000 => 'five',
                    $capital < 10000000 => 'quarter',default => 'crore',
                };
                break;
            case 'brn-rajasthan':
            case 'darpan-profile':
            case 'startup-recognition':
            case 'ngo-tax-approvals':
            case 'csr-support':
            case 'gst-consultation':
            case 'tax-planning':
            case 'tds-statements':
            case 'nri-advisory':
            case 'nri-return':
                break;
            default:
                $review();
        }
        if ($key !== null && ! isset($rates[$key])) {
            $review();
        }
        $charge = $key === null ? 0 : (int) round($rates[$key] * 100) * $count;
        $label = $key === null ? 'No filing charge for this scope' : config("government_fees.$slug.rates.$key.0");

        return ['government' => $charge, 'portal_tax' => $tax, 'charge_label' => ($count > 1 ? "$count × " : '').$label];
    }
}

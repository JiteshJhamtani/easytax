<?php

namespace App\Services;

class ServicePreview
{
    /** @return array<string, mixed> */
    public function definition(string $slug): array
    {
        $catalogue = config('service_previews');

        abort_unless(isset($catalogue[$slug]), 404);

        return $catalogue[$slug];
    }

    /** @return array{sections: array<string, mixed>, documents: list<array<string, mixed>>} */
    public function schema(string $slug): array
    {
        $definition = $this->definition($slug);
        $sections = [];
        if ($definition['pricing']) {
            $sections['scope'] = $this->section('Work requested', $definition['pricing']);
        }
        $sections['client'] = $this->section('Applicant contact', [
            'applicant_name' => ['label' => 'Applicant or organisation name'],
            'contact_person' => ['label' => 'Contact person'],
            'contact_phone' => ['label' => 'Phone with country code'],
            'email' => ['label' => 'Applicant email', 'type' => 'email', 'required' => $slug === 'brn-rajasthan'],
        ]);
        $sections['details'] = $this->section('Service details', $definition['fields']);

        $documents = [];
        foreach ($definition['documents'] as $name => $document) {
            $documents[] = $document + [
                'name' => $name, 'required' => true, 'max_files' => 3, 'max_mb' => 5,
                'mimes' => ['pdf', 'jpg', 'jpeg', 'png', 'xlsx', 'csv'],
            ];
        }

        return ServiceDetails::add($slug, ['sections' => $sections, 'documents' => $documents]);
    }

    /**
     * @param  array<string, array<string, mixed>>  $definitions
     * @return array{label: string, fields: list<array<string, mixed>>}
     */
    public function section(string $label, array $definitions): array
    {
        $fields = [];
        foreach ($definitions as $name => $definition) {
            $type = isset($definition['options']) ? 'select' : ($definition['type'] ?? 'text');
            $field = $definition + ['name' => $name, 'type' => $type, 'required' => true, 'width' => 'half'];
            if ($type === 'number') {
                $field['validation'] = 'integer|min:'.($definition['minimum'] ?? 0).'|max:999999999999';
            }
            if ($type === 'text' || $type === 'textarea') {
                $field['validation'] = $type === 'text' ? 'string|max:255' : 'string|max:2000';
            }
            $fields[] = $field;
        }

        return ['label' => $label, 'fields' => $fields];
    }

    /**
     * Preview amounts are professional fees in whole rupees, never payment quotes.
     *
     * @param  array<string, string|int|null>  $answers
     * @return array{fee: int|float|null, status: string, reason: string, key?: string|null}
     */
    public function estimate(string $slug, array $answers): array
    {
        return $this->resolve($this->definition($slug), $answers);
    }

    /**
     * @param  array<string, mixed>  $definition
     * @param  array<string, string|int|null>  $answers
     * @return array{fee: int|float|null, status: string, reason: string, key?: string|null}
     */
    public function resolve(array $definition, array $answers): array
    {
        $review = ['fee' => null, 'status' => 'review', 'reason' => 'A specialist must confirm the scope and fee.'];
        if (! isset($definition['driver'])) {
            return $review;
        }

        $driver = $definition['driver'];
        $value = $answers[$driver] ?? null;
        $incomplete = false;
        foreach ($definition['requires'] ?? [] as $key => $expected) {
            if (! isset($answers[$key])) {
                $incomplete = true;
            } elseif ($answers[$key] !== $expected) {
                return $review;
            }
        }

        $fee = null;
        $key = null;
        if ($value === null) {
            $fee = min($definition['fees'] ?? array_column($definition['bands'], 'fee'));
            $reason = 'Complete the work requested section to refine the estimate.';
        } elseif (isset($definition['bands'])) {
            $minimum = $definition['pricing'][$driver]['minimum'];
            if (filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => $minimum, 'max_range' => 999999999999]]) === false) {
                return $review;
            }
            foreach ($definition['bands'] as $index => $band) {
                if ($band['through'] === null || (int) $value <= $band['through']) {
                    $key = 'band_'.$index;
                    $fee = $band['fee'];
                    $reason = $band['label'];
                    break;
                }
            }
        } else {
            $key = (string) $value;
            $fee = $definition['fees'][$value] ?? null;
            $reason = $definition['pricing'][$driver]['options'][$value] ?? '';
        }

        if ($fee === null) {
            return $review;
        }
        if ($incomplete && $value !== null) {
            $reason .= ' · Confirm the remaining scope questions.';
        }

        return [
            'key' => $key,
            'fee' => $fee,
            'status' => $value === null ? 'from' : ($incomplete ? 'provisional' : 'estimate'),
            'reason' => $reason,
        ];
    }
}

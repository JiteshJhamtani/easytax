<?php

namespace App\Services;

class ServiceDetails
{
    /** @param array<string,mixed> $schema
     * @return array<string,mixed>
     */
    public static function add(string $slug, array $schema): array
    {
        $details = config('service_details.'.$slug, []);
        if (! $details) {
            return $schema;
        }
        $known = collect($schema['sections'])->pluck('fields')->collapse()->keyBy('name');
        $documents = array_column($schema['documents'] ?? [], null, 'name');
        $fields = [];
        foreach ($details as $name => $item) {
            if ($item['type'] === 'file') {
                unset($item['type']);
                $documents[$name] ??= $item + ['name' => $name, 'max_files' => 3, 'max_mb' => 5, 'mimes' => ['pdf', 'jpg', 'jpeg', 'png', 'xlsx', 'csv']];
            } elseif (! $known->has($name)) {
                $item['name'] = $name;
                if (in_array($item['type'], ['text', 'textarea'], true)) {
                    $item['validation'] ??= $item['type'] === 'text' ? 'string|max:255' : 'string|max:2000';
                }
                $fields[] = $item;
            }
        }
        if ($slug === 'iec-application') {
            foreach ($schema['sections']['details']['fields'] as $index => $field) {
                if ($field['name'] === 'office_addresses') {
                    $schema['sections']['details']['fields'][$index]['required_when'] = [['field' => 'branch_count', 'values' => [], 'minimum' => 1]];
                }
            }
        }
        if ($fields) {
            $schema['sections']['delivery'] ??= ['label' => 'Delivery details', 'fields' => []];
            array_push($schema['sections']['delivery']['fields'], ...$fields);
        }
        $rules = match ($slug) {
            'brn-rajasthan' => ['authority', 'acting_for_applicant', ['yes']],
            'ngo-tax-approvals' => ['prior', 'prior_approval', ['yes']],
            'startup-recognition' => ['pitch', 'support', ['application', 'setup']],
            'shop-act' => ['roster', 'work', ['records']],
            default => null,
        };
        if ($rules && isset($documents[$rules[0]])) {
            $documents[$rules[0]]['required_when'] = [['field' => $rules[1], 'values' => $rules[2]]];
        }
        $schema['documents'] = array_values($documents);

        return $schema;
    }
}

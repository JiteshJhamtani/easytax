<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class FormSchema
{
    /** Keep site-specific additions while replacing the fields owned by the new intake. */
    public function intake(string $slug, array $legacy): array
    {
        $template = config("agent_forms.$slug");
        if (! $template) {
            return $legacy;
        }

        $retired = match ($slug) {
            'itr-filing' => ['applicant_name', 'itr_year_2', 'itr_year_3'],
            'gst-return-filing' => ['plan'],
            default => [],
        };
        $sections = $template['sections'];
        $original = collect($legacy['sections'] ?? [])->pluck('fields')->collapse()->keyBy('name');
        $known = array_fill_keys($retired, true);
        foreach ($sections as $id => $section) {
            foreach ($section['fields'] as $index => $field) {
                $key = $field['name'];
                $known[$key] = true;
                $sections[$id]['fields'][$index] = $field + array_intersect_key($original->get($key, []), array_flip(['help', 'label_hi', 'help_hi', 'disabled_years']));
            }
        }
        foreach ($legacy['sections'] ?? [] as $id => $section) {
            foreach ($section['fields'] ?? [] as $field) {
                if (! isset($known[$field['name']])) {
                    $sections[$id] ??= ['fields' => []] + $section;
                    $sections[$id]['fields'][] = $field;
                    $known[$field['name']] = true;
                }
            }
        }
        $documents = array_column($template['documents'], null, 'name');
        foreach ($legacy['documents'] ?? [] as $doc) {
            $key = $doc['name'];
            $documents[$key] = isset($documents[$key])
                ? $documents[$key] + array_intersect_key($doc, array_flip(['help', 'label_hi', 'help_hi', 'template_url']))
                : $doc;
        }

        return ['sections' => $sections, 'documents' => array_values($documents)] + $legacy + $template;
    }

    public static function years(array $field): array
    {
        $date = now('Asia/Kolkata');
        $latest = $date->year - ($date->month < 4 ? 2 : 1);
        $options = $field['options'];
        if (! empty($field['automatic_years'])) {
            $options = [];
            foreach (range($latest, $latest - 4) as $year) {
                $options[sprintf('%d-%02d', $year, ($year + 1) % 100)] = sprintf('FY %d–%02d (AY %d–%02d)', $year, ($year + 1) % 100, $year + 1, ($year + 2) % 100);
            }
        }
        krsort($options);
        $field['options'] = $options;
        $field['current_year'] = array_key_first($options);

        return $field;
    }

    public static function visible(array $item, array $values): bool
    {
        $conditions = $item['conditions'] ?? [];
        if (! empty($item['when_field'])) {
            $conditions[] = ['field' => $item['when_field'], 'values' => $item['when_values'] ?? []];
        }

        return ! $conditions || self::matches($conditions, $item['match'] ?? 'all', $values);
    }

    public static function required(array $item, array $values): bool
    {
        return ! empty($item['required']) || (! empty($item['required_when'])
            && self::matches($item['required_when'], $item['required_match'] ?? 'all', $values));
    }

    private static function matches(array $conditions, string $mode, array $values): bool
    {
        $any = $mode === 'any';
        foreach ($conditions as $condition) {
            $value = $values[$condition['field']] ?? '';
            $matched = isset($condition['minimum']) ? (is_numeric($value) && $value >= $condition['minimum']) : is_scalar($value) && (empty($condition['values'])
                ? filled($value)
                : in_array(trim((string) $value), $condition['values'], true));
            if ($matched === $any) {
                return $any;
            }
        }

        return ! $any;
    }

    public static function maxKilobytes(array $document): int
    {
        return 1024 * min(5, max(1, (int) ($document['max_mb'] ?? 5)));
    }

    public static function metadata(array $schema): array
    {
        $items = collect($schema['sections'])->pluck('fields')->flatten(1)->keyBy('name');
        foreach ($schema['documents'] ?? [] as $document) {
            $items->put('documents['.$document['name'].']', $document);
        }

        return $items->map(fn (array $item): array => array_intersect_key($item, array_flip(['when_field', 'when_values', 'conditions', 'match', 'required_when', 'required_match', 'width', 'label_hi', 'help', 'help_hi', 'required', 'max_files', 'template_url'])))
            ->filter(fn (array $item): bool => count(array_filter($item)) > (int) ($item['required'] ?? false))->all();
    }

    /** Load private service definitions even when the server caches its PHP configuration. */
    public function definitions(): array
    {
        $forms = config('service_forms', []) + config('agent_forms', []);
        $disk = Storage::disk('private');
        foreach ($disk->files('form-builder/services') as $file) {
            if (! str_ends_with($file, '.json')) {
                continue;
            }
            $slug = pathinfo($file, PATHINFO_FILENAME);
            $forms[$slug] = json_decode(File::get($disk->path($file)), true, flags: JSON_THROW_ON_ERROR);
        }

        return $forms;
    }

    public function create(string $slug, array $schema): void
    {
        if (! preg_match('/^[a-zA-Z0-9_-]{1,200}$/D', $slug) || config("service_forms.$slug") !== null) {
            throw ValidationException::withMessages(['slug' => 'Choose a unique service key using letters, digits, hyphens or underscores.']);
        }

        $this->validate($slug, ['sections' => []], $schema);
        $disk = Storage::disk('private');
        $path = "form-builder/services/$slug.json";
        if ($disk->exists($path)) {
            throw ValidationException::withMessages(['slug' => 'A saved form already exists for this service key.']);
        }
        $disk->makeDirectory('form-builder/services');
        File::replace($disk->path($path), json_encode($schema, JSON_THROW_ON_ERROR));
    }

    public function state(string $slug): array
    {
        $file = Storage::disk('private')->path('form-builder/'.hash('sha256', $slug).'.json');

        return is_file($file) ? json_decode(File::get($file), true, flags: JSON_THROW_ON_ERROR) : [];
    }

    public function save(string $slug, string $action, array $schema, string $revision): void
    {
        Cache::lock('schema:'.$slug, 10)->block(3, function () use ($slug, $action, $schema, $revision): void {
            $state = $this->state($slug);
            $current = $state['published'] ?? config("service_forms.$slug");
            if ($revision !== ($state['revision'] ?? 'initial')) {
                throw ValidationException::withMessages(['form_schema' => 'A newer version exists. Reload before saving.']);
            }
            if ($action === 'restore') {
                $schema = $state['history'][$schema['version'] ?? ''] ?? [];
            }
            $this->validate($slug, $current, $schema);
            if ($action === 'draft') {
                $state['draft'] = $schema;
            } else {
                $state['history'][now()->format('Y-m-d H:i:s.u')] = $current;
                $state['published'] = $schema;
                unset($state['draft']);
            }
            $state['revision'] = (string) Str::uuid();
            $disk = Storage::disk('private');
            $disk->makeDirectory('form-builder');
            File::replace($disk->path('form-builder/'.hash('sha256', $slug).'.json'), json_encode($state, JSON_THROW_ON_ERROR));
        });
    }

    private function validate(string $slug, array $current, array $schema): void
    {
        $common = [
            'name' => 'required|regex:/^[a-z][a-z0-9_]{0,79}$/|distinct',
            'label' => 'required|string|max:255', 'required' => 'required|boolean',
            'when_field' => 'nullable|string', 'when_values' => 'nullable|array', 'when_values.*' => 'string',
            'help' => 'nullable|string|max:500', 'help_hi' => 'nullable|string|max:500', 'label_hi' => 'nullable|string|max:255',
        ];
        foreach (['conditions', 'required_when'] as $group) {
            $common[$group] = 'sometimes|array|list|max:8';
            $common[$group.'.*'] = 'array:field,values,minimum';
            $common[$group.'.*.minimum'] = 'sometimes|integer|min:0';
            $common[$group.'.*.field'] = 'required|string|max:80';
            $common[$group.'.*.values'] = 'present|array|list|max:100';
            $common[$group.'.*.values.*'] = 'required|string|max:255';
        }
        $common += ['match' => 'sometimes|in:all,any', 'required_match' => 'sometimes|in:all,any', 'width' => 'sometimes|in:auto,half,full'];
        $rules = ['documents.*.max_mb' => 'sometimes|integer|between:1,5', 'banner_url' => 'nullable|url:https', 'hide_banner' => 'sometimes|boolean', 'sections' => 'required|array', 'sections.*.fields' => 'present|array', 'sections.*.label' => 'required|string', 'sections.*.label_hi' => 'nullable|string|max:255',
            'documents' => 'present|array', 'documents.*.max_files' => 'sometimes|integer|between:1,12',
            'documents.*.template_url' => 'nullable|url:https',
            'documents.*.mimes' => 'required|array', 'documents.*.mimes.*' => 'in:pdf,jpg,jpeg,png,xls,xlsx,ods,csv,doc,docx,zip,mp3,wav',
            'sections.*.fields.*.type' => 'required|in:select,text,number,email,date,password,textarea',
            'sections.*.fields.*.options' => 'sometimes|array', 'sections.*.fields.*.options.*' => 'string',
            'sections.*.fields.*.validation' => 'nullable|string'];
        foreach ($common as $key => $rule) {
            $rules['sections.*.fields.*.'.$key] = $rules['documents.*.'.$key] = $rule;
        }
        Validator::make($schema, $rules)->validate();
        $reject = static function (string $message): never {
            throw ValidationException::withMessages(['form_schema' => $message]);
        };
        foreach (array_keys($schema['sections']) as $key) {
            if (! preg_match('/^[a-zA-Z0-9_-]+$/', $key)) {
                $reject('Invalid section key.');
            }
        }
        $fields = collect($schema['sections'])->pluck('fields')->flatten(1)->keyBy('name');
        $original = collect($current['sections'])->pluck('fields')->flatten(1)->keyBy('name');
        $protected = ['pan_number', 'gst_number', 'type_user', 'itr_year_1', 'has_business', 'has_salary', 'has_capital_gains', 'turnover', 'bank_account_type', 'income_over_250k', 'gst_type', 'annual_turnover_range', 'frequency_of_return', 'monthly_bill_count', 'financial_year', 'month', 'quarter', 'number_of_partners', 'number_of_directors', 'number_of_members', 'primary_bank', 'mobile', 'starting_quarter', 'membership_mode', 'first_name', 'last_name', 'ifsc_code', 'bank_account_number',
            'type_of_property', 'office_ownership', 'trademark_type', 'current_usage_status', 'entity_type'];
        foreach ($original->only($protected) as $key => $field) {
            if (! empty($fields->get($key)['conditions']) || ! empty($fields->get($key)['required_when']) ||
                ($fields->get($key)['required'] ?? null) !== $field['required'] ||
                ($fields->get($key)['type'] ?? null) !== $field['type'] || ($fields->get($key)['when_field'] ?? '') !== ($field['when_field'] ?? '') || ($fields->get($key)['when_values'] ?? []) !== ($field['when_values'] ?? []) ||
                ($key !== 'itr_year_1' && array_keys($field['options'] ?? []) !== array_keys($fields->get($key)['options'] ?? []))) {
                $reject("Keep the system field $key and its option keys.");
            }
        }
        if ($fields->has('itr_year_1')) {
            if (empty($fields->get('itr_year_1')['options'])) {
                $reject('Choose at least one filing year.');
            }
            $year = self::years($fields->get('itr_year_1'));
            if (! is_array($year['disabled_years'] ?? []) || ! array_diff(array_keys($year['options']), $year['disabled_years'] ?? [])) {
                $reject('Enable at least one filing year.');
            }
            foreach (array_keys($year['options']) as $value) {
                if (! preg_match('/^\d{4}-\d{2}$/D', $value)) {
                    $reject('Use YYYY-YY filing year keys.');
                }
            }
        }
        foreach ($fields as $key => $field) {
            if (in_array($key, ['documents', 'draft_id', 'reuse', 'retained', 'agent_notes', 'skip_history', 'reuse_consent', 'applied_coupon', 'coupon', 'coupon_code', 'code', 'service_id', 'agent_id', 'submit', 'action', 'elements'], true)
                || ($field['type'] === 'select' && empty($field['options']))) {
                $reject("Invalid field or missing choices for $key.");
            }
            if (($field['validation'] ?? '') !== ($original->get($key)['validation'] ?? '')) {
                foreach (explode('|', $field['validation'] ?? '') as $rule) {
                    if ($rule !== '' && ! preg_match('/^(required|nullable|string|email|date|numeric|integer|before:today|(digits|size|min|max):\d+|in:[\w,-]+)$/D', $rule)) {
                        $reject("Unsupported rule for $key.");
                    }
                }
            }
        }
        $documents = collect($schema['documents'])->keyBy('name');
        foreach ($current['documents'] ?? [] as $document) {
            $name = $document['name'];
            if (($document['required'] || $name === 'other_documents') && ! $documents->has($name)) {
                $reject("Keep the configured document key $name.");
            }
        }
        foreach ($documents as $name => $document) {
            $limit = $name === 'other_documents' && $slug === 'itr-filing' ? 12 : 10;
            if (($document['max_files'] ?? 1) > $limit) {
                $reject("Check the file limit for $name.");
            }
        }
        foreach ([...$fields->values(), ...$schema['documents']] as $item) {
            $dependencies = [...($item['conditions'] ?? []), ...($item['required_when'] ?? [])];
            if (! empty($item['when_field'])) {
                $dependencies[] = ['field' => $item['when_field']];
            }
            foreach ($dependencies as $condition) {
                $source = $fields->get($condition['field']);
                if (! $source || $source['name'] === $item['name'] || ! empty($source['when_field']) || ! empty($source['conditions']) || $source['type'] === 'password') {
                    $reject("Conditions on {$item['name']} must reference a different, always visible field.");
                }
            }
        }
    }
}

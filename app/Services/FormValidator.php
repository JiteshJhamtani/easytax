<?php

namespace App\Services;

use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class FormValidator
{
    /** Shared by browser constraints and server validation for the catalogue forms. */
    public const CATALOGUE_PATTERNS = [
        'account_number' => '[0-9]{5,30}',
        'pan_number' => '[A-Za-z]{5}[0-9]{4}[A-Za-z]',
        'tan' => '[A-Za-z]{4}[0-9]{5}[A-Za-z]',
        'ifsc_code' => '[A-Za-z]{4}0[A-Za-z0-9]{6}',
        'gstin' => '[0-9]{2}[A-Za-z0-9]{13}',
        'contact_phone' => '\+?[0-9](?:[ \-]?[0-9]){7,14}',
    ];

    public function validate(string $serviceSlug, array $input): array
    {
        $serviceConfig = config("service_forms.$serviceSlug");

        if (! $serviceConfig) {
            throw ValidationException::withMessages([
                'service' => 'Invalid service selected.',
            ]);
        }

        $grouped = $serviceSlug === 'fpo-registration' && ($input['membership_mode'] ?? null) === 'grouped';
        if ($grouped) {
            $input['number_of_members'] = 0;
        }

        $rules = [];
        $messages = [];
        $options = [];

        foreach ($serviceConfig['sections'] as $section) {
            foreach ($section['fields'] as $field) {

                $fieldName = $field['name'];

                if (! FormSchema::visible($field, $input)) {
                    $rules[$fieldName] = ['exclude'];

                    continue;
                }
                if (isset($field['options'])) {
                    $options[$fieldName] = array_keys($field['options']);
                    if ($fieldName === 'itr_year_1') {
                        $disabledYears = $field['disabled_years'] ?? [];
                    }
                }

                $field['required'] = FormSchema::required($field, $input);
                $validation = trim($field['validation'] ?? '');
                if ($validation === '') {
                    $type = match ($field['type']) {
                        'email' => 'email',
                        'number' => 'numeric',
                        'date' => 'date',
                        default => 'string',
                    };
                    $validation = (empty($field['required']) ? 'nullable|' : 'required|').$type;
                }
                $rules[$fieldName] = explode('|', $validation);
                if (empty($field['required']) && ! str_contains($validation, 'exclude_unless:')) {
                    $rules[$fieldName] = array_values(array_diff($rules[$fieldName], ['required']));
                    if (! in_array('nullable', $rules[$fieldName], true)) {
                        $rules[$fieldName][] = 'nullable';
                    }
                }
                if (! empty($field['required']) && ! in_array('required', $rules[$fieldName], true)) {
                    $rules[$fieldName][] = 'required';
                }
                if ($field['type'] === 'select' && ! empty($options[$fieldName])) {
                    $rules[$fieldName][] = Rule::in($options[$fieldName]);
                }
                if (preg_match('/^(director|member|partner)_(\d+)_/', $fieldName, $matches)
                    && isset($input['number_of_'.$matches[1].'s']) && (int) $matches[2] > (int) $input['number_of_'.$matches[1].'s']) {
                    $rules[$fieldName] = ['exclude'];
                }
                if (preg_match('/(^|_)mobile$/', $fieldName)) {
                    $rules[$fieldName][] = 'digits:10';
                }

                if (! empty($field['required'])) {
                    $messages["{$fieldName}.required"] = "{$field['label']} is required.";
                }
            }
        }

        if (str_starts_with($serviceSlug, ServiceRateCard::PREFIX)) {
            foreach (self::CATALOGUE_PATTERNS as $name => $pattern) {
                if (isset($rules[$name]) && $rules[$name] !== ['exclude']) {
                    $rules[$name][] = 'regex:/^'.$pattern.'$/D';
                }
            }
        }

        if ($serviceSlug === 'itr-filing') {
            if (is_string($input['date_of_birth'] ?? null) && preg_match('/^(\d{2})-(\d{2})-(\d{4})$/', $input['date_of_birth'], $parts)) {
                $input['date_of_birth'] = $parts[3].'-'.$parts[2].'-'.$parts[1];
            }
            $rules['primary_bank'] = 'required|integer|between:1,4';
            $rules['applicant_authorization'] = 'accepted';
            $rules['call_agent_only'] = 'sometimes|boolean';
            $rules['country'] = 'sometimes|in:India';
            foreach (range(1, 4) as $index) {
                $suffix = $index === 1 ? '' : '_'.$index;
                $keys = ['ifsc_code'.$suffix, 'bank_account_number'.$suffix, 'bank_account_type'.$suffix];
                $active = $index === 1 || ($input['primary_bank'] ?? null) == $index || collect($keys)->contains(fn (string $key): bool => filled($input[$key] ?? null));
                $presence = $active ? 'required' : 'nullable';
                $rules[$keys[0]] = [$presence, 'regex:/^[A-Za-z]{4}0[A-Za-z0-9]{6}$/'];
                $rules[$keys[1]] = [$presence, 'string', 'max:40'];
                $rules[$keys[2]] = [$presence, Rule::in($options['bank_account_type'])];
            }
            $rules['itr_year_1'] = ['required', Rule::in(array_diff($options['itr_year_1'], $disabledYears ?? []))];
            $rules['itr_year_2'] = 'prohibited';
            $rules['itr_year_3'] = 'prohibited';
            $rules['type_user'] = 'required|in:vle,user';
            foreach (['has_salary', 'has_business', 'has_capital_gains'] as $source) {
                $rules[$source] = 'required|in:yes,no';
            }
            $rules['turnover'] = 'exclude_unless:has_business,yes|required|in:less_than_20l,more_than_20l';
            $rules['income_over_250k'] = ($input['itr_year_1'] ?? null) === $options['itr_year_1'][0]
                ? 'required|in:yes,no,unsure'
                : 'required|in:yes';
        }

        if ($serviceSlug === 'gst-return-filing') {
            $regular = ($input['gst_type'] ?? null) === 'regular';
            $rules['gst_type'] = 'required|in:regular,composition';
            $rules['annual_turnover_range'] = $regular ? 'required|in:nil,upto_35,above_35' : 'required|in:nil_turnover,with_turnover';
            $rules['frequency_of_return'] = $regular ? 'required|in:monthly,quarterly,annual' : 'required|in:quarterly,annual_gstr4';
            $rules['plan'] = 'nullable|in:one_time';
            foreach (['month' => 'monthly', 'quarter' => 'quarterly'] as $field => $frequency) {
                $rules[$field] = ["exclude_unless:frequency_of_return,{$frequency}", 'required', Rule::in($options[$field])];
            }
        }

        if ($serviceSlug === 'gst-annual-package') {
            $rules['monthly_bill_count'] = 'required|integer|min:0';
            $rules['financial_year'] = ['required', Rule::in($options['financial_year'])];
        }

        $nilReturn = $serviceSlug === 'gst-return-filing'
            && in_array($input['annual_turnover_range'] ?? null, ['nil', 'nil_turnover'], true);
        $allowed = array_column($serviceConfig['documents'] ?? [], 'name');
        $rules['documents'] = ['sometimes', $allowed ? 'array:'.implode(',', $allowed) : 'prohibited'];
        foreach ($serviceConfig['documents'] ?? [] as $document) {
            $name = $document['name'];
            $key = 'documents.'.$name;
            if (! FormSchema::visible($document, $input)) {
                $rules[$key] = 'prohibited';

                continue;
            }
            $required = FormSchema::required($document, $input) && ! ($nilReturn && $name === 'return_doc_1');
            $presence = $required ? 'required' : 'nullable';

            if ($serviceSlug === 'itr-filing') {
                $source = match ($name) {
                    'form_16' => 'has_salary',
                    'profit_loss_statement', 'balance_sheet' => 'has_business',
                    'broker_statement' => 'has_capital_gains',
                    default => null,
                };
                if ($source && ($input[$source] ?? null) !== 'yes') {
                    $rules[$key] = 'prohibited';

                    continue;
                }

            }
            foreach (['number_of_directors', 'number_of_members', 'number_of_partners'] as $countField) {
                if ((isset($options[$countField], $input[$countField]) || ($grouped && $countField === 'number_of_members')) && preg_match('/_(\d+)$/', $name, $matches)
                    && (int) $matches[1] > (int) $input[$countField]) {
                    $rules[$key] = 'prohibited';

                    continue 2;
                }
            }
            if (($document['max_files'] ?? 1) > 1) {
                $rules[$key] = [$presence, 'array', 'list', 'max:'.$document['max_files']];
                $key .= '.*';
                $presence = 'required';
            }
            $rules[$key] = [$presence, 'file', 'max:'.FormSchema::maxKilobytes($document)];
            if (! empty($document['mimes'])) {
                $rules[$key][] = 'extensions:'.implode(',', $document['mimes']);
                $rules[$key][] = 'mimes:'.implode(',', $document['mimes']);
            }
        }

        $data = Validator::make($input, $rules, $messages)->validate();
        unset($data['documents']);

        if ($serviceSlug === 'catalog-tds-statements' && (int) round($data['deduction_total'] * 100) !== (int) round($data['challan_total'] * 100) && blank($data['allocation_note'] ?? null)) {
            throw ValidationException::withMessages(['allocation_note' => 'Explain the difference between deductions and challan allocations.']);
        }

        if ($serviceSlug === 'gst-annual-package') {
            $data['turnover'] = (int) $data['monthly_bill_count'] >= ApplicationPricing::HIGHER_BILL_BAND
                ? 'more_than_15' : 'less_than_15';
        }

        if ($serviceSlug === 'gst-return-filing') {
            $data['plan'] = 'one_time';
        }

        if ($serviceSlug === 'itr-filing') {
            $data['applicant_name'] = trim(($data['first_name'] ?? '').' '.($data['last_name'] ?? ''));
            $sources = array_filter([
                'has_salary' => 'Salary',
                'has_business' => 'Business / Other income',
                'has_capital_gains' => 'Capital gains',
            ], static fn (string $field): bool => $data[$field] === 'yes', ARRAY_FILTER_USE_KEY);

            if ($sources === []) {
                throw ValidationException::withMessages(['has_salary' => 'Select at least one source of income.']);
            }

            $applicant = $data['type_user'] === 'vle' ? 'Self' : 'Customer';
            $data['filing_summary'] = $applicant.' · ITR · FY '.$data['itr_year_1'].' · '.implode(' + ', $sources);
        }

        return $data;
    }
}

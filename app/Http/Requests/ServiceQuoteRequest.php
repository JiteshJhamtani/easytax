<?php

namespace App\Http\Requests;

use App\Services\FormSchema;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ServiceQuoteRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        $card = $this->attributes->get('rate_card');
        abort_unless($card, 404);
        $fields = $card['definition']['pricing'];
        $rules = [
            'version' => ['required', 'integer', Rule::in([$card['version']])],
            'answers' => ['required', 'array:'.implode(',', array_keys($fields))],
        ];
        foreach ($fields as $name => $field) {
            if (! FormSchema::visible($field, (array) $this->input('answers', []))) {
                $rules["answers.$name"] = ['exclude'];

                continue;
            }
            $rules["answers.$name"] = isset($field['options'])
                ? ['required', 'string', Rule::in(array_keys($field['options']))]
                : ['required', 'integer', 'min:'.$field['minimum'], 'max:999999999999'];
        }

        return $rules;
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['version.in' => 'Rates changed. Reload the form to see current fees.'];
    }
}

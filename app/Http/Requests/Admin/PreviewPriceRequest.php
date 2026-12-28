<?php

namespace App\Http\Requests\Admin;

use App\Services\ServicePreview;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class PreviewPriceRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(ServicePreview $preview): array
    {
        $fields = $preview->definition($this->route('slug'))['pricing'];
        $rules = ['answers' => $fields ? ['present', 'array:'.implode(',', array_keys($fields))] : 'prohibited'];
        foreach ($fields as $name => $field) {
            $rules["answers.$name"] = isset($field['options'])
                ? ['nullable', 'string', Rule::in(array_keys($field['options']))]
                : ['nullable', 'integer', 'min:'.$field['minimum'], 'max:999999999999'];
        }

        return $rules;
    }
}

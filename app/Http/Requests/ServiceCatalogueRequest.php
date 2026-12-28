<?php

namespace App\Http\Requests;

use App\Services\ServiceCatalogue;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ServiceCatalogueRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'q' => ['nullable', 'string', 'max:100'],
            'catalogue' => ['nullable', 'string', 'in:new'],
            'category' => ['nullable', 'string', Rule::in(array_keys(ServiceCatalogue::CATEGORIES))],
            'type' => ['nullable', 'string', Rule::in(array_keys(ServiceCatalogue::TYPES))],
            'fee' => ['nullable', 'string', Rule::in(array_keys(ServiceCatalogue::FEES))],
            'sort' => ['nullable', 'string', Rule::in(array_keys(ServiceCatalogue::SORTS))],
        ];
    }
}

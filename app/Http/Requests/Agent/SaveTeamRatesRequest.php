<?php

namespace App\Http\Requests\Agent;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SaveTeamRatesRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'sub_agent_id' => ['nullable', 'integer', Rule::exists('users', 'id')->where('parent_id', $this->user()->id)->where('role', 'AGENT')],
            'version' => ['required', 'integer', 'min:1'],
            'rates' => ['required', 'array', 'max:30'],
            'rates.*' => ['required', 'array:fee,commission'],
            'rates.*.fee' => ['present', 'nullable', 'required_with:rates.*.commission', 'decimal:0,2', 'min:1', 'max:99999999.99'],
            'rates.*.commission' => ['present', 'nullable', 'required_with:rates.*.fee', 'decimal:0,2', 'min:0', 'max:99999999.99'],
        ];
    }
}

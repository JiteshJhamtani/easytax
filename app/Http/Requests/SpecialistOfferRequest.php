<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SpecialistOfferRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->routeIs('admin.*') ? in_array(strtoupper($this->user()->role), ['ADMIN', 'SUPER_ADMIN'], true) : $this->user()->isAgent();
    }

    /** @return array<string,mixed> */
    public function rules(): array
    {
        $rules = [
            'action' => ['required', Rule::in($this->routeIs('admin.*') ? ['offer', 'decline'] : ['price', 'accept', 'decline'])],
            'revision' => ['required', 'integer', 'min:0'],
        ];
        if ($this->input('action') === 'accept') {
            return $rules + ['payable' => 'required|integer|min:100'];
        }
        $money = 'required|numeric|decimal:0,2|min:0|max:10000000';
        if (in_array($this->input('action'), ['offer', 'price'], true)) {
            $rules += ['fee' => $money.'|min:1', 'commission' => $money.'|lt:fee'];
        }
        if ($this->input('action') === 'offer') {
            $rules += ['scope' => 'required|string|max:1000', 'charges' => 'required|string|max:255',
                'government' => $money, 'portal_tax' => $money, 'valid_days' => 'required|integer|between:1,30'];
        }

        return $rules;
    }
}

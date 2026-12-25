<?php

namespace App\Http\Requests\AgentCreator;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;

class StoreAgentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return auth()->check() && auth()->user()->isAgentCreator();
    }

    protected function prepareForValidation(): void
    {
        foreach (['name', 'address'] as $field) {
            if ($this->has($field)) {
                $val = trim((string) $this->input($field));
                $this->merge([$field => $val === '' ? null : $val]);
            }
        }

        if ($this->has('email')) {
            $this->merge([
                'email' => Str::lower(trim((string) $this->input('email'))),
            ]);
        }

        foreach (['mobile_number', 'whatsapp_no'] as $phoneField) {
            if ($this->has($phoneField)) {
                $val = trim((string) $this->input($phoneField));
                $this->merge([$phoneField => $val === '' ? null : $val]);
            }
        }
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', 'unique:users,email'],
            'password' => ['nullable', 'string', 'min:6'],
            'mobile_number' => ['nullable', 'string', 'regex:/^[0-9+\-\s()]{7,20}$/', 'max:20'],
            'whatsapp_no' => ['nullable', 'string', 'regex:/^[0-9+\-\s()]{7,20}$/', 'max:20'],
            'address' => ['nullable', 'string', 'max:500'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'email.unique' => 'An account with this email address already exists.',
            'mobile_number.regex' => 'Please enter a valid mobile number (7 to 20 digits).',
            'whatsapp_no.regex' => 'Please enter a valid WhatsApp number (7 to 20 digits).',
        ];
    }
}

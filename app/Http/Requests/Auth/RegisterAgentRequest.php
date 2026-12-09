<?php

namespace App\Http\Requests\Auth;

use App\Models\AgentRequest;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class RegisterAgentRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if ($this->has('email')) {
            $this->merge([
                'email' => Str::lower(trim((string) $this->input('email'))),
            ]);
        }

        if ($this->has('name')) {
            $this->merge([
                'name' => trim((string) $this->input('name')),
            ]);
        }

        if ($this->has('mobile_number')) {
            $mobile = trim((string) $this->input('mobile_number'));
            $this->merge([
                'mobile_number' => $mobile === '' ? null : $mobile,
            ]);
        }
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'email' => [
                'required',
                'string',
                'email',
                'max:255',
                'unique:users,email',
                Rule::unique('agent_requests', 'email')->where('status', AgentRequest::STATUS_PENDING),
            ],
            'mobile_number' => ['nullable', 'string', 'regex:/^[0-9+\-\s()]{7,20}$/', 'max:20'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'email.unique' => 'An account or pending registration request already exists for this email address.',
            'mobile_number.regex' => 'Please enter a valid mobile number (7 to 20 digits).',
        ];
    }
}

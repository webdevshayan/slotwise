<?php

namespace App\Http\Requests\Auth;

use Illuminate\Foundation\Http\FormRequest;

final class LoginRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'email' => ['required', 'string', 'email:rfc', 'max:255'],
            'password' => ['required', 'string'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'email.required' => 'We need your email to log you in.',
            'email.email' => 'That does not look like a valid email address.',
            'password.required' => 'Please enter your password.',
        ];
    }

    public function loginEmail(): string
    {
        return $this->string('email')->lower()->toString();
    }

    public function loginPassword(): string
    {
        return $this->string('password')->toString();
    }
}

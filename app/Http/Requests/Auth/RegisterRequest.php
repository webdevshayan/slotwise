<?php

namespace App\Http\Requests\Auth;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Registration payload per contracts/api.md:
 * {tenant_name, slug, name, email, password}. `slug` is optional — derived
 * from the tenant name when omitted (the wizard previews it client-side).
 */
final class RegisterRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, string>|string>
     */
    public function rules(): array
    {
        return [
            'tenant_name' => ['required', 'string', 'max:60'],
            'slug' => ['nullable', 'string', 'max:40', 'regex:'.config()->string('slotwise.slug_regex')],
            'name' => ['required', 'string', 'max:80'],
            'email' => ['required', 'string', 'lowercase', 'email:rfc', 'max:255', 'unique:users,email'],
            'password' => ['required', 'string', 'min:'.config()->integer('slotwise.password_min_length')],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'tenant_name.required' => 'Your business name is required.',
            'slug.regex' => 'Workspace address may only contain lowercase letters, numbers and dashes (3-40 characters).',
            'email.unique' => 'An account with this email already exists — try logging in instead.',
            'password.min' => 'Passwords must be at least :min characters long.',
        ];
    }

    public function tenantName(): string
    {
        return $this->string('tenant_name')->toString();
    }

    public function requestedSlug(): ?string
    {
        $slug = $this->string('slug')->toString();

        return $slug === '' ? null : $slug;
    }

    public function ownerName(): string
    {
        return $this->string('name')->toString();
    }

    public function ownerEmail(): string
    {
        return $this->string('email')->lower()->toString();
    }

    public function password(): string
    {
        return $this->string('password')->toString();
    }
}

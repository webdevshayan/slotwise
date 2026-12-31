<?php

namespace App\Http\Requests;

use App\Models\Staff;
use App\Models\User;
use App\Support\Tenancy\TenantContext;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Translation\PotentiallyTranslatedString;

/**
 * Staff fields per contracts/data.md: hex color validated app-side; the
 * optional user link must live in the SAME tenant and may only be linked
 * once per tenant (composite UNIQUE(tenant_id, user_id) backs this at the
 * DB layer; the closure rule gives the friendly 422).
 */
final class StaffRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'title' => ['required', 'string', 'max:80'],
            'color' => ['required', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'user_id' => ['nullable', 'integer', function (string $attribute, mixed $value, Closure $fail): void {
                if (is_int($value) || is_string($value) && ctype_digit($value)) {
                    $this->validateLink((int) $value, $fail);
                }
            }],
        ];
    }

    /**
     * @param  Closure(string): PotentiallyTranslatedString  $fail
     */
    private function validateLink(int $userId, Closure $fail): void
    {
        $user = User::query()->find($userId);

        if ($user === null) {
            $fail('The linked account does not exist.');

            return;
        }

        if ($user->tenant_id !== TenantContext::requiredId()) {
            $fail('That account belongs to a different workspace.');

            return;
        }

        $currentStaff = $this->route('staff');
        $ignoreId = $currentStaff instanceof Staff ? $currentStaff->id : null;

        $taken = Staff::query()
            ->where('user_id', $userId)
            ->when($ignoreId !== null, fn ($query) => $query->whereKeyNot($ignoreId))
            ->exists();

        if ($taken) {
            $fail('That account is already linked to another staff member.');
        }
    }

    public function staffTitle(): string
    {
        return $this->string('title')->toString();
    }

    public function staffColor(): string
    {
        return $this->string('color')->toString();
    }

    public function linkedUserId(): ?int
    {
        return $this->filled('user_id') ? $this->integer('user_id') : null;
    }
}

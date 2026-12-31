<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * POST /{slug}/book payload (contracts/api.md public routes). Service and
 * staff existence within the resolved tenant is checked in the controller
 * (mismatch → 404 per contracts/booking.md step 2). `notes` feeds the
 * client's encrypted notes — the only route that writes them.
 */
final class PublicBookingRequest extends FormRequest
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
            'service_id' => ['required', 'integer'],
            'staff_id' => ['required', 'integer'],
            'starts_at' => ['required', 'string', 'max:32'],
            'client' => ['required', 'array'],
            'client.name' => ['required', 'string', 'max:100'],
            'client.email' => ['required', 'email', 'max:200'],
            'client.phone' => ['nullable', 'string', 'max:30'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ];
    }

    /**
     * @return array{name: string, email: string|null, phone: string|null, notes: string|null}
     */
    public function clientPayload(): array
    {
        return [
            'name' => $this->string('client.name')->toString(),
            'email' => $this->nullOrString('client.email'),
            'phone' => $this->nullOrString('client.phone'),
            'notes' => $this->nullOrString('notes'),
        ];
    }

    private function nullOrString(string $key): ?string
    {
        $value = $this->string($key)->toString();

        return $value === '' ? null : $value;
    }
}

<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * POST /appointments (dashboard booking, contracts/api.md app routes).
 * Either an existing client_id or a client{name,email,phone} sub-object;
 * both resolve to the same booking path with the 422 SLOT_TAKEN behavior
 * identical to public booking (contracts/booking.md).
 */
final class DashboardBookingRequest extends FormRequest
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
            'client_id' => ['required_without:client', 'nullable', 'integer'],
            'client' => ['required_without:client_id', 'nullable', 'array'],
            'client.name' => ['required_with:client', 'string', 'max:100'],
            'client.email' => ['nullable', 'email', 'max:200'],
            'client.phone' => ['nullable', 'string', 'max:30'],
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
            'notes' => null, // notes inputs are a public-booking-route concern (contracts/booking.md)
        ];
    }

    private function nullOrString(string $key): ?string
    {
        $value = $this->string($key)->toString();

        return $value === '' ? null : $value;
    }
}

<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Reschedule payloads (dashboard + signed client flow, contracts/api.md):
 * the new start time. Slot-grid alignment, window containment and conflict
 * re-validation happen in the booking algorithm (contracts/booking.md).
 */
final class RescheduleRequest extends FormRequest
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
            'starts_at' => ['required', 'string', 'max:32'],
        ];
    }

    public function startsAt(): string
    {
        return $this->string('starts_at')->toString();
    }
}

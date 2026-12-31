<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Service fields per contracts/data.md: duration 5–480 min, price in minor
 * units (>= 0), buffer 0–120 min. Names may repeat within a tenant on
 * purpose — no uniqueness validation here.
 */
final class ServiceRequest extends FormRequest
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
            'name' => ['required', 'string', 'max:100'],
            'duration_min' => ['required', 'integer', 'min:5', 'max:480'],
            'price' => ['required', 'integer', 'min:0', 'max:4294967295'],
            'buffer_min' => ['sometimes', 'integer', 'min:0', 'max:120'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'duration_min.min' => 'Services must run at least 5 minutes.',
            'duration_min.max' => 'Services cannot run longer than 8 hours.',
            'price.min' => 'Prices cannot be negative.',
            'buffer_min.max' => 'Buffers are capped at 2 hours.',
        ];
    }

    public function serviceName(): string
    {
        return $this->string('name')->toString();
    }

    public function durationMin(): int
    {
        return $this->integer('duration_min');
    }

    public function price(): int
    {
        return $this->integer('price');
    }

    public function bufferMin(): int
    {
        return $this->integer('buffer_min');
    }
}

<?php

namespace App\Http\Requests;

use App\Models\AvailabilityException;
use App\Models\Staff;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Carbon;
use Illuminate\Translation\PotentiallyTranslatedString;

/**
 * Per-date availability exception (contracts/data.md): is_off (day off) or
 * a custom_window replacing the template — at least one must be present.
 * One exception per staff per date (unique gate → friendly 422).
 */
final class AvailabilityExceptionRequest extends FormRequest
{
    private const TIME_PATTERN = '/^([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/';

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        // Cross-field checks hang off `date` (always present) because rules on
        // an absent `custom_window` key would never run.
        return [
            'date' => ['required', 'date', 'date_format:Y-m-d', function (string $attribute, mixed $value, Closure $fail): void {
                $this->validateUniqueness($value, $fail);
                $this->validateEitherOption($fail);
                $this->validateWindowPairs($fail);
            }],
            'is_off' => ['boolean'],
            'custom_window' => ['nullable', 'array', 'max:4'],
            'custom_window.*.start' => ['required_with:custom_window', 'string', 'regex:'.self::TIME_PATTERN],
            'custom_window.*.end' => ['required_with:custom_window', 'string', 'regex:'.self::TIME_PATTERN],
        ];
    }

    /**
     * is_off or custom_window (or both — is_off wins) must be meaningful.
     *
     * @param  Closure(string): PotentiallyTranslatedString  $fail
     */
    private function validateEitherOption(Closure $fail): void
    {
        if ($this->boolean('is_off') === false && ! is_array($this->input('custom_window'))) {
            $fail('Mark the day off or provide a custom window.');
        }
    }

    /**
     * @param  Closure(string): PotentiallyTranslatedString  $fail
     */
    private function validateWindowPairs(Closure $fail): void
    {
        foreach ($this->windowPairs() as $index => $pair) {
            if ($pair['start'] >= $pair['end']) {
                $fail('Custom window '.($index + 1).': the end time must be after the start time.');

                return;
            }
        }
    }

    /**
     * @param  Closure(string): PotentiallyTranslatedString  $fail
     */
    private function validateUniqueness(mixed $value, Closure $fail): void
    {
        if (! is_string($value) || Carbon::hasFormat($value, 'Y-m-d') === false) {
            return; // format rule already failed
        }

        $staff = $this->route('staff');

        if (! $staff instanceof Staff) {
            return;
        }

        $exists = AvailabilityException::query()
            ->where('staff_id', $staff->id)
            ->whereDate('date', $value)
            ->exists();

        if ($exists) {
            $fail('An exception already exists for that date — delete it first.');
        }
    }

    /**
     * Normalized window pairs; empty when absent or malformed.
     *
     * @return array<int, array{start: string, end: string}>
     */
    private function windowPairs(): array
    {
        $window = $this->input('custom_window');

        if (! is_array($window)) {
            return [];
        }

        $pairs = [];

        foreach (array_values($window) as $pair) {
            if (! is_array($pair)) {
                continue;
            }

            $start = $pair['start'] ?? null;
            $end = $pair['end'] ?? null;

            if (! is_string($start) || ! is_string($end)) {
                continue;
            }

            $pairs[] = ['start' => $this->normalizeTime($start), 'end' => $this->normalizeTime($end)];
        }

        return $pairs;
    }

    /**
     * HH:MM[:SS] → HH:MM:SS for comparison and storage.
     */
    public function normalizeTime(string $time): string
    {
        return strlen($time) === 5 ? $time.':00' : $time;
    }

    public function exceptionDate(): string
    {
        $date = $this->input('date');

        return is_string($date) ? $date : '';
    }

    public function isDayOff(): bool
    {
        return $this->boolean('is_off');
    }

    /**
     * @return list<array{start: string, end: string}>|null
     */
    public function customWindow(): ?array
    {
        if (! is_array($this->input('custom_window'))) {
            return null;
        }

        return array_values($this->windowPairs());
    }
}

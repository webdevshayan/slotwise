<?php

namespace App\Http\Requests;

use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Translation\PotentiallyTranslatedString;

/**
 * Weekly availability template (contracts/api.md): up to seven rows, one
 * window per weekday, start_time < end_time. A second window for the same
 * weekday is a 422 (contracts/data.md unique gate).
 */
final class AvailabilityRequest extends FormRequest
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
        return [
            'rules' => ['present', 'array', 'max:7', function (string $attribute, mixed $value, Closure $fail): void {
                $this->validateWindows($value, $fail);
            }],
            'rules.*.weekday' => ['required', 'integer', 'between:0,6'],
            'rules.*.start_time' => ['required', 'string', 'regex:'.self::TIME_PATTERN],
            'rules.*.end_time' => ['required', 'string', 'regex:'.self::TIME_PATTERN],
        ];
    }

    /**
     * @param  Closure(string): PotentiallyTranslatedString  $fail
     */
    private function validateWindows(mixed $value, Closure $fail): void
    {
        $seen = [];

        foreach ($this->rows($value) as $row) {
            $weekday = $row['weekday'] ?? null;
            $start = $row['start_time'] ?? null;
            $end = $row['end_time'] ?? null;

            if (in_array($weekday, $seen, true)) {
                $fail('Weekday '.(is_scalar($weekday) ? (string) $weekday : '?').' has more than one window — one window per day.');

                return;
            }
            $seen[] = $weekday;

            if (is_string($start) && is_string($end) && $this->normalizeTime($start) >= $this->normalizeTime($end)) {
                $fail('Weekday '.(is_scalar($weekday) ? (string) $weekday : '?').': the end time must be after the start time.');

                return;
            }
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function rows(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        /** @var list<array<string, mixed>> $rows */
        $rows = array_values(array_filter($value, is_array(...)));

        return $rows;
    }

    /**
     * HH:MM[:SS] → HH:MM:SS for comparison and storage.
     */
    public function normalizeTime(string $time): string
    {
        return strlen($time) === 5 ? $time.':00' : $time;
    }

    /**
     * @return list<array{weekday: int, start_time: string, end_time: string}>
     */
    public function weeklyRules(): array
    {
        $rules = [];

        foreach ($this->rows($this->input('rules')) as $row) {
            $weekday = $row['weekday'] ?? null;
            $start = $row['start_time'] ?? null;
            $end = $row['end_time'] ?? null;

            if (! is_numeric($weekday) || ! is_string($start) || ! is_string($end)) {
                continue;
            }

            $rules[] = [
                'weekday' => (int) $weekday,
                'start_time' => $this->normalizeTime($start),
                'end_time' => $this->normalizeTime($end),
            ];
        }

        return $rules;
    }
}

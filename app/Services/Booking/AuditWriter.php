<?php

namespace App\Services\Booking;

use App\Models\AuditLog;
use DateTimeInterface;

/**
 * Audit row writer (contracts/booking.md entry contract). Always called in
 * the same DB transaction as the state change it describes — audit never
 * lost, never orphaned. diff_json carries only the changed top-level fields
 * as before/after plus the `_actor` kind.
 */
final class AuditWriter
{
    private function __construct() {}

    /**
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     */
    public static function write(
        int $tenantId,
        string $action,
        string $subjectType,
        int $subjectId,
        array $before,
        array $after,
        BookingActor $actor,
    ): AuditLog {
        return AuditLog::query()->create([
            'tenant_id' => $tenantId,
            'user_id' => $actor->userId,
            'action' => $action,
            'subject_type' => $subjectType,
            'subject_id' => $subjectId,
            'diff_json' => [
                'before' => self::normalize($before),
                'after' => self::normalize($after),
                '_actor' => $actor->kind,
            ],
        ]);
    }

    /**
     * Datetimes become UTC ISO-8601 strings (reschedule diffs per the
     * contract); everything else passes through unchanged.
     *
     * @param  array<string, mixed>  $fields
     * @return array<string, mixed>
     */
    private static function normalize(array $fields): array
    {
        foreach ($fields as $key => $value) {
            if ($value instanceof DateTimeInterface) {
                $fields[$key] = $value->format('Y-m-d\TH:i:s\Z');
            }
        }

        return $fields;
    }
}

<?php

namespace App\Services\Availability;

use Carbon\CarbonImmutable;

/**
 * A half-open [start, end) interval in UTC. Availability windows and booked
 * blocks both normalize to this shape so the math stays dialect- and
 * timezone-neutral (contracts/booking.md).
 */
final class Window
{
    public function __construct(
        public readonly CarbonImmutable $start,
        public readonly CarbonImmutable $end,
    ) {}

    /**
     * Builds the UTC window for a calendar date + HH:MM(:SS) pair, with the
     * day interpreted in the tenant timezone. The caller passes the date as
     * a calendar value (its Y-m-d in UTC is the calendar day); Inverted or
     * overnight windows are rejected at validation and defensively produce
     * no window here.
     */
    public static function forDate(CarbonImmutable $date, string $timezone, string $start, string $end): ?self
    {
        if (strcmp($start, $end) >= 0) {
            return null;
        }

        $day = $date->format('Y-m-d');

        return new self(
            CarbonImmutable::parse($day.' '.$start, $timezone)->utc(),
            CarbonImmutable::parse($day.' '.$end, $timezone)->utc(),
        );
    }

    public function overlaps(self $other): bool
    {
        return $this->start < $other->end && $other->start < $this->end;
    }

    public function minutes(): int
    {
        return (int) $this->start->diffInMinutes($this->end);
    }
}

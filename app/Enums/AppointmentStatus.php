<?php

namespace App\Enums;

enum AppointmentStatus: string
{
    case Booked = 'booked';
    case Done = 'done';
    case Cancelled = 'cancelled';
    case NoShow = 'no_show';

    /**
     * State machine per contracts/booking.md: booked → done | cancelled |
     * no_show, plus booked → booked (reschedule with new times). The
     * terminal states accept nothing further — server-enforced by
     * AppointmentLifecycle, never by the client.
     */
    public function canTransitionTo(self $to): bool
    {
        return match ($this) {
            self::Booked => in_array($to, [self::Done, self::Cancelled, self::NoShow, self::Booked], true),
            self::Done, self::Cancelled, self::NoShow => false,
        };
    }
}

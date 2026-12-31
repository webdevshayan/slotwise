<?php

namespace App\Services\Booking;

use App\Enums\AppointmentSource;
use App\Enums\UserRole;
use App\Models\User;

/**
 * Who is performing a booking or lifecycle change (contracts/booking.md
 * audit entry contract). `kind` lands in diff_json._actor; `userId` is null
 * for anonymous public signed-URL actions.
 */
final class BookingActor
{
    private function __construct(
        public readonly AppointmentSource $source,
        public readonly string $kind,
        public readonly ?int $userId,
    ) {}

    /** Anonymous visitor acting through a signed public link. */
    public static function publicClient(): self
    {
        return new self(AppointmentSource::Public, 'client', null);
    }

    /** Authenticated session user — owner or staff by role. */
    public static function fromUser(User $user): self
    {
        return new self(
            AppointmentSource::Dashboard,
            $user->role === UserRole::Owner ? 'owner' : 'staff',
            $user->id,
        );
    }
}

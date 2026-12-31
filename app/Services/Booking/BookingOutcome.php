<?php

namespace App\Services\Booking;

use App\Models\Appointment;
use App\Models\Client;

/**
 * Result of a successful booking (contracts/booking.md step 9): the created
 * appointment and the client record it was attached to.
 */
final class BookingOutcome
{
    public function __construct(
        public readonly Appointment $appointment,
        public readonly Client $client,
        public readonly bool $clientCreated,
    ) {}
}

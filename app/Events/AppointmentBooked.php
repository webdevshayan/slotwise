<?php

namespace App\Events;

use App\Models\Appointment;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Fired AFTER a booking commits — public book, dashboard book, and reschedule
 * all emit it once the appointment row is durable (M8, contracts/booking.md
 * ".ics email-on-book"). Slotwise's booking engine (BUILDER-2) owns the
 * dispatch sites; BUILDER-3 owns this event + its SendAppointmentConfirmation
 * listener (see issue #11).
 *
 * Consumers must stay cheap: the appointment is already committed, so mail
 * work happens on the queue via the listener's ShouldQueue mailable.
 */
final class AppointmentBooked
{
    use Dispatchable;

    public function __construct(public readonly Appointment $appointment) {}
}

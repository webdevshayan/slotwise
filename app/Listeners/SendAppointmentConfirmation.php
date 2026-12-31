<?php

namespace App\Listeners;

use App\Events\AppointmentBooked;
use App\Mail\AppointmentConfirmed;
use App\Mail\BookingInviteData;
use Illuminate\Support\Facades\Mail;

/**
 * M8 (contracts/booking.md ".ics email-on-book"): every committed book/
 * reschedule queues the calendar invite. Tenant-scoped data is resolved here
 * into BookingInviteData (request context) so the queued mailable carries
 * primitives only. The mailable itself implements ShouldQueue (ADR-004), so
 * a send failure can never fail the booking.
 *
 * Registered by Laravel's automatic event discovery (app/Listeners).
 */
final class SendAppointmentConfirmation
{
    public function handle(AppointmentBooked $event): void
    {
        $invite = BookingInviteData::fromAppointment($event->appointment);

        if ($invite->clientEmail === null) {
            return; // no recipient: clients without an email cannot be invited
        }

        Mail::to($invite->clientEmail)->queue(new AppointmentConfirmed($invite));
    }
}

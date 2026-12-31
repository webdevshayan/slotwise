<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Attachment;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * M8 (contracts/booking.md): queued calendar-invite email sent after every
 * successful book/reschedule. Carries BookingInviteData (primitives resolved
 * in the request context) so the worker never runs tenant-scoped queries.
 * Send failures never fail the booking — the appointment row already
 * committed and the queue retries (ADR-004).
 */
final class AppointmentConfirmed extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public function __construct(public readonly BookingInviteData $invite) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: sprintf(
                'Confirmed: %s on %s',
                $this->invite->serviceName,
                $this->invite->startsAt->format('D, d M Y H:i'),
            ),
            from: $this->fromMailbox(),
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'mail.appointment-confirmed',
            with: [
                'serviceName' => $this->invite->serviceName,
                'tenantName' => $this->invite->tenantName,
                'staffTitle' => $this->invite->staffTitle,
                'clientName' => $this->invite->clientName,
                'startsAtUtc' => $this->invite->startsAt->format('l, F j, Y \a\t H:i \U\T\C'),
            ],
        );
    }

    /**
     * @return array<int, Attachment>
     */
    public function attachments(): array
    {
        return [
            Attachment::fromData(fn (): string => CalendarInvite::forInvite($this->invite))
                ->as('invite.ics')
                ->withMime('text/calendar; method=REQUEST; charset=UTF-8'),
        ];
    }

    private function fromMailbox(): ?string
    {
        $fallback = config('mail.from.address');

        if ($this->invite->organizerEmail !== null) {
            return $this->invite->organizerEmail;
        }

        return is_string($fallback) ? $fallback : null;
    }
}

<?php

namespace App\Mail;

use Illuminate\Support\Carbon;

/**
 * RFC 5545 text/calendar assembly for a booked appointment (M8,
 * contracts/booking.md ".ics email-on-book contract"): METHOD:REQUEST, stable
 * UID `appointment-{id}@{tenant-slug}` (a reschedule re-sends the same UID
 * with new times), UTC DTSTART/DTEND, SUMMARY = service name, ORGANIZER =
 * tenant owner mailbox, ATTENDEE = client email. Pure function of its
 * arguments — no models, no I/O, no tenant scoping.
 */
final class CalendarInvite
{
    private const FOLD_AT = 75;

    private const FOLD_WITHOUT_CONTINUATION = 74;

    public static function forInvite(BookingInviteData $invite): string
    {
        $lines = [
            'BEGIN:VCALENDAR',
            'VERSION:2.0',
            'PRODID:-//Slotwise//Booking//EN',
            'CALSCALE:GREGORIAN',
            'METHOD:REQUEST',
            'BEGIN:VEVENT',
            self::uid($invite),
            'DTSTAMP:'.self::utc(Carbon::now()),
            'DTSTART:'.self::utc($invite->startsAt),
            'DTEND:'.self::utc($invite->endsAt),
            'SUMMARY:'.self::escape($invite->serviceName),
            'DESCRIPTION:'.self::escape(self::description($invite)),
            'ORGANIZER;CN='.self::escape($invite->tenantName).':mailto:'.$invite->organizerEmail,
            'ATTENDEE;CN='.self::escape($invite->clientName).';ROLE=REQ-PARTICIPANT:mailto:'.$invite->clientEmail,
            'STATUS:CONFIRMED',
            'END:VEVENT',
            'END:VCALENDAR',
        ];

        return self::fold(implode("\r\n", $lines)."\r\n");
    }

    private static function uid(BookingInviteData $invite): string
    {
        return sprintf('UID:appointment-%d@%s', $invite->appointmentId, $invite->tenantSlug);
    }

    private static function description(BookingInviteData $invite): string
    {
        return sprintf(
            '%s with %s at %s (%d min).',
            $invite->serviceName,
            $invite->staffTitle,
            $invite->tenantName,
            (int) $invite->startsAt->diffInMinutes($invite->endsAt),
        );
    }

    private static function utc(Carbon $moment): string
    {
        return $moment->copy()->utc()->format('Ymd\THis\Z');
    }

    /**
     * RFC 5545 TEXT escaping: backslash, semicolon, comma, and newlines.
     */
    private static function escape(string $text): string
    {
        return str_replace(
            ["\r\n", "\r", "\n", '\\', ';', ','],
            ['\\n', '\\n', '\\n', '\\\\', '\\;', '\\,'],
            $text,
        );
    }

    /**
     * Fold physical lines longer than 75 octets with CRLF + single-space
     * continuations, never splitting a UTF-8 multibyte character.
     */
    private static function fold(string $text): string
    {
        $folded = [];

        foreach (explode("\r\n", $text) as $line) {
            while (strlen($line) > self::FOLD_AT) {
                $head = mb_strcut($line, 0, self::FOLD_WITHOUT_CONTINUATION, 'UTF-8');
                $folded[] = $head;
                $line = ' '.mb_strcut($line, strlen($head), null, 'UTF-8');
            }

            $folded[] = $line;
        }

        return implode("\r\n", $folded);
    }
}

{{--
    Plain-text body for the M8 calendar-invite email. The authoritative
    invite payload is the attached invite.ics (contracts/booking.md); this
    view is the human-readable fallback.
--}}
Hello {{ $clientName }},

{{ $tenantName }} has confirmed your appointment.

    {{ $serviceName }} with {{ $staffTitle }}
    {{ $startsAtUtc }}

A calendar invitation is attached — add it to your calendar to keep the
appointment in sync. To cancel or reschedule, contact {{ $tenantName }}.

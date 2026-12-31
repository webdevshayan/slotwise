<?php

namespace App\Mail;

use App\Models\Appointment;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Carbon;

/**
 * Immutable payload for the M8 calendar invite (contracts/booking.md
 * ".ics email-on-book"). All tenant-scoped data is resolved HERE — in the
 * request/listener context where TenantContext exists — so the queued
 * Mailable carries primitives only and never runs a tenant-scoped query in
 * the queue worker (ARCHITECTURE.md: queue jobs resolve tenants from their
 * payload, never via scoped lookups).
 */
final class BookingInviteData
{
    public function __construct(
        public readonly int $appointmentId,
        public readonly string $tenantSlug,
        public readonly string $tenantName,
        public readonly string $serviceName,
        public readonly string $staffTitle,
        public readonly string $clientName,
        public readonly ?string $clientEmail,
        public readonly ?string $organizerEmail,
        public readonly Carbon $startsAt,
        public readonly Carbon $endsAt,
    ) {}

    public static function fromAppointment(Appointment $appointment): self
    {
        $tenant = Tenant::query()->findOrFail($appointment->tenant_id);
        $service = $tenant->services()->findOrFail($appointment->service_id);
        $staff = $tenant->staff()->findOrFail($appointment->staff_id);
        $client = $tenant->clients()->findOrFail($appointment->client_id);

        return new self(
            appointmentId: $appointment->id,
            tenantSlug: $tenant->slug,
            tenantName: $tenant->name,
            serviceName: $service->name,
            staffTitle: $staff->title,
            clientName: $client->name,
            clientEmail: $client->email,
            organizerEmail: self::organizerMailbox($tenant),
            startsAt: $appointment->starts_at->copy()->utc(),
            endsAt: $appointment->ends_at->copy()->utc(),
        );
    }

    private static function organizerMailbox(Tenant $tenant): ?string
    {
        $owner = $tenant->owners()->first();

        return $owner instanceof User ? $owner->email : null;
    }
}

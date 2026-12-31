<?php

namespace App\Services\Booking;

use App\Enums\AppointmentStatus;
use App\Enums\ReminderChannel;
use App\Exceptions\SlotTakenException;
use App\Models\Appointment;
use App\Models\Client;
use App\Models\Reminder;
use App\Models\Service;
use App\Models\Staff;
use App\Models\Tenant;
use App\Services\Availability\AvailabilityEngine;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

/**
 * The booking algorithm (contracts/booking.md, ADR-003): validate the slot
 * against the availability engine, then one transaction with the 3-layer
 * defense — (a) SELECT ... FOR UPDATE on the staff's overlapping rows,
 * (b) in-transaction re-validation via a fresh engine read, (c) the
 * composite UNIQUE(tenant_id, staff_id, starts_at) whose violation is
 * caught and mapped to a friendly SLOT_TAKEN (never a 500).
 */
final class BookingService
{
    public function __construct(private readonly AvailabilityEngine $engine) {}

    /**
     * @param  array{name: string, email: string|null, phone: string|null, notes: string|null}  $client
     */
    public function book(
        Tenant $tenant,
        Service $service,
        Staff $staff,
        CarbonImmutable $start,
        array $client,
        BookingActor $actor,
        ?Client $existingClient = null,
    ): BookingOutcome {
        $this->assertSlotOfferable($tenant, $staff, $service, $start);

        return BookingTransaction::runOrSlotTaken(function () use ($tenant, $service, $staff, $start, $client, $actor, $existingClient): BookingOutcome {
            $this->reserveSlot($tenant, $service, $staff, $start);

            $clientModel = $existingClient ?? $this->getOrCreateClient($tenant, $client);
            $appointment = $this->createAppointment($tenant, $service, $staff, $clientModel, $start, $actor);

            AuditWriter::write(
                $tenant->id,
                'appointment.booked',
                'appointment',
                $appointment->id,
                [],
                ['status' => AppointmentStatus::Booked->value],
                $actor,
            );

            $this->createReminder($tenant, $appointment);

            return new BookingOutcome($appointment, $clientModel, $clientModel->wasRecentlyCreated);
        });
    }

    /**
     * Layers (a) + (b): lock the rows that could neighbour the slot, then
     * re-read the engine inside the transaction. Shared with reschedule,
     * which runs it inside its own outer transaction (contracts/booking.md:
     * reschedule reuses the full booking algorithm).
     */
    public function reserveSlot(Tenant $tenant, Service $service, Staff $staff, CarbonImmutable $start): void
    {
        $end = $start->addMinutes($service->duration_min);
        $maxBuffer = Service::withoutTenantScope()
            ->where('tenant_id', $tenant->id)
            ->max('buffer_min');
        $belt = is_numeric($maxBuffer) ? (int) $maxBuffer : 0;

        // Layer (a): row locks. sqlite ignores lockForUpdate (single-writer
        // serialization is the lock there); pgsql takes real row locks.
        Appointment::withoutTenantScope()
            ->where('tenant_id', $tenant->id)
            ->where('staff_id', $staff->id)
            ->where('starts_at', '<', $end->addMinutes($belt))
            ->where('ends_at', '>', $start->subMinutes($belt))
            ->lockForUpdate()
            ->get();

        // Layer (b): re-validation against a fresh engine read (template +
        // exceptions + booked blocks, buffer-aware). A lost race or an
        // already-occupied slot is rejected here as SLOT_TAKEN — the
        // contracted friendly outcome for any post-throttle conflict.
        if (! $this->isSlotOnGrid($tenant, $staff, $service, $start)) {
            throw SlotTakenException::slotTaken();
        }
    }

    /**
     * Step-3 validation (contracts/booking.md): the instant is future,
     * aligned to the slot grid and fits [duration + buffer] inside the
     * resolved window — WITHOUT booked blocks, which are layer b's job
     * (SLOT_TAKEN). Pre-transaction; failures are VALIDATION 422.
     */
    public function assertSlotOfferable(Tenant $tenant, Staff $staff, Service $service, CarbonImmutable $start): void
    {
        $fits = $start->greaterThan(CarbonImmutable::now()) && $this->fitsAWindow($tenant, $staff, $service, $start);

        if (! $fits) {
            throw ValidationException::withMessages([
                'starts_at' => 'That time is not available — pick a slot from the calendar.',
            ]);
        }
    }

    private function isSlotOnGrid(Tenant $tenant, Staff $staff, Service $service, CarbonImmutable $start): bool
    {
        return in_array(
            $this->slotKey($tenant, $start),
            $this->engine->slots($tenant, $staff, $service, $start),
            true,
        );
    }

    /**
     * Mirrors the engine's grid stepping (duration_min granularity, full
     * span inside the window) against the block-free windows. Integer
     * timestamp math — exact for any rule with second precision.
     */
    private function fitsAWindow(Tenant $tenant, Staff $staff, Service $service, CarbonImmutable $start): bool
    {
        $spanSeconds = ($service->duration_min + $service->buffer_min) * 60;
        $stepSeconds = $service->duration_min * 60;

        foreach ($this->engine->windows($tenant, $staff, $start) as $window) {
            $offset = $start->getTimestamp() - $window->start->getTimestamp();
            $remaining = $window->end->getTimestamp() - $start->getTimestamp();

            if ($offset >= 0 && $remaining >= $spanSeconds && $offset % $stepSeconds === 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * Parses a client-supplied start time. Naive values ("2026-01-15 09:00")
     * are interpreted in the tenant timezone; values carrying an offset
     * (ISO-8601) are taken as-is. Returns the UTC instant.
     */
    public function resolveStart(Tenant $tenant, string $value): CarbonImmutable
    {
        $hasOffset = preg_match('/(?:Z|[+-]\d{2}:?\d{2})$/', trim($value)) === 1;
        $timezone = $hasOffset ? null : $tenant->timezone;

        try {
            return CarbonImmutable::parse(trim($value), $timezone)->utc();
        } catch (\Throwable) {
            throw ValidationException::withMessages([
                'starts_at' => 'That time could not be understood — pick a slot from the calendar.',
            ]);
        }
    }

    /**
     * @param  array{name: string, email: string|null, phone: string|null, notes: string|null}  $client
     */
    private function getOrCreateClient(Tenant $tenant, array $client): Client
    {
        if ($client['email'] !== null) {
            $existing = Client::withoutTenantScope()
                ->where('tenant_id', $tenant->id)
                ->where('email', strtolower($client['email']))
                ->first();

            if ($existing !== null) {
                return $existing;
            }
        }

        return Client::withoutTenantScope()->create([
            'tenant_id' => $tenant->id,
            'name' => $client['name'],
            'email' => $client['email'],
            'phone' => $client['phone'],
            'notes_encrypted' => $client['notes'],
        ]);
    }

    private function createAppointment(
        Tenant $tenant,
        Service $service,
        Staff $staff,
        Client $client,
        CarbonImmutable $start,
        BookingActor $actor,
    ): Appointment {
        return Appointment::withoutTenantScope()->create([
            'tenant_id' => $tenant->id,
            'staff_id' => $staff->id,
            'service_id' => $service->id,
            'client_id' => $client->id,
            'starts_at' => $start,
            'ends_at' => $start->addMinutes($service->duration_min),
            'status' => AppointmentStatus::Booked,
            'source' => $actor->source,
        ]);
    }

    private function createReminder(Tenant $tenant, Appointment $appointment): void
    {
        $offsetMinutes = config()->integer('slotwise.reminder_offset_hours') * 60;

        Reminder::query()->create([
            'tenant_id' => $tenant->id,
            'appointment_id' => $appointment->id,
            'channel' => ReminderChannel::Email,
            'scheduled_for' => $appointment->starts_at->copy()->subMinutes($offsetMinutes),
        ]);
    }

    /**
     * The engine returns slot strings in tenant timezone ("09:00"); the same
     * normalization on the booking instant makes grid membership a string
     * comparison and keeps DST handling inside the engine.
     */
    private function slotKey(Tenant $tenant, CarbonImmutable $start): string
    {
        $local = $start->setTimezone($tenant->timezone);

        // Mirrors the engine's formatter exactly (seconds-only check).
        return $local->format('s') === '00' ? $local->format('H:i') : $local->format('H:i:s');
    }
}

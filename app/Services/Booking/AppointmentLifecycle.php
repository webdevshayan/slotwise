<?php

namespace App\Services\Booking;

use App\Enums\AppointmentStatus;
use App\Enums\ReminderChannel;
use App\Exceptions\SlotTakenException;
use App\Exceptions\TransitionInvalidException;
use App\Models\Appointment;
use App\Models\Reminder;
use App\Models\Service;
use App\Models\Staff;
use App\Models\Tenant;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Appointment lifecycle state machine (contracts/booking.md): booked →
 * done | cancelled | no_show, booked → booked (reschedule). Every state
 * change writes exactly one audit_log row in the same transaction; illegal
 * transitions raise 422 TRANSITION_INVALID and write no audit row.
 */
final class AppointmentLifecycle
{
    public function __construct(private readonly BookingService $booking) {}

    /**
     * A terminal transition (done / cancelled / no_show). The row is locked
     * so concurrent transitions serialize; the second one sees the terminal
     * status and fails without writing audit.
     */
    public function transition(Appointment $appointment, AppointmentStatus $to, BookingActor $actor): Appointment
    {
        return DB::transaction(function () use ($appointment, $to, $actor): Appointment {
            $locked = $this->lockAppointment($appointment->id, (int) $appointment->tenant_id);

            if (! $locked->status->canTransitionTo($to) || $to === AppointmentStatus::Booked) {
                throw TransitionInvalidException::from($locked->status, $to);
            }

            $beforeStatus = $locked->status->value;
            $locked->update(['status' => $to]);

            AuditWriter::write(
                (int) $locked->tenant_id,
                $this->actionFor($to),
                'appointment',
                $locked->id,
                ['status' => $beforeStatus],
                ['status' => $to->value],
                $actor,
            );

            return $locked;
        });
    }

    /**
     * booked → booked with new times, reusing the full booking algorithm
     * (lock + re-validate + unique catch). Writes the reschedule diff
     * (starts_at/ends_at, UTC ISO-8601) and re-targets the unsent reminder.
     */
    public function reschedule(Appointment $appointment, CarbonImmutable $newStart, BookingActor $actor): Appointment
    {
        /** @var Tenant $tenant */
        $tenant = $appointment->tenant;
        /** @var Staff $staff */
        $staff = $appointment->staff;
        /** @var Service $service */
        $service = $appointment->service;

        try {
            return DB::transaction(function () use ($appointment, $tenant, $staff, $service, $newStart, $actor): Appointment {
                $locked = $this->lockAppointment($appointment->id, $tenant->id);

                if (! $locked->status->canTransitionTo(AppointmentStatus::Booked)) {
                    throw TransitionInvalidException::from($locked->status, AppointmentStatus::Booked);
                }

                $this->booking->reserveSlot($tenant, $service, $staff, $newStart);

                $newEnd = $newStart->addMinutes($service->duration_min);
                $beforeStart = $locked->starts_at;
                $beforeEnd = $locked->ends_at;

                $locked->update([
                    'starts_at' => $newStart,
                    'ends_at' => $newEnd,
                ]);

                AuditWriter::write(
                    $tenant->id,
                    'appointment.rescheduled',
                    'appointment',
                    $locked->id,
                    [
                        'starts_at' => $beforeStart,
                        'ends_at' => $beforeEnd,
                    ],
                    [
                        'starts_at' => $newStart,
                        'ends_at' => $newEnd,
                    ],
                    $actor,
                );

                $this->retargetReminder($tenant, $locked);

                return $locked;
            });
        } catch (UniqueConstraintViolationException) {
            throw SlotTakenException::slotTaken();
        }
    }

    private function lockAppointment(int $id, int $tenantId): Appointment
    {
        /** @var Appointment $locked */
        $locked = Appointment::withoutTenantScope()
            ->whereKey($id)
            ->where('tenant_id', $tenantId)
            ->lockForUpdate()
            ->firstOrFail();

        return $locked;
    }

    private function actionFor(AppointmentStatus $to): string
    {
        return match ($to) {
            AppointmentStatus::Done => 'appointment.completed',
            AppointmentStatus::Cancelled => 'appointment.cancelled',
            AppointmentStatus::NoShow => 'appointment.no_show',
            AppointmentStatus::Booked => 'appointment.rescheduled',
        };
    }

    /**
     * A rescheduled appointment keeps status booked, so the stale unsent
     * reminder (old time) must go; a fresh row is created for the new time.
     * firstOrCreate keeps the idempotency the unique index promises even
     * when rescheduling back onto an instant whose reminder already fired.
     */
    private function retargetReminder(Tenant $tenant, Appointment $appointment): void
    {
        Reminder::withoutTenantScope()
            ->where('tenant_id', $tenant->id)
            ->where('appointment_id', $appointment->id)
            ->whereNull('sent_at')
            ->delete();

        Reminder::withoutTenantScope()->firstOrCreate([
            'tenant_id' => $tenant->id,
            'appointment_id' => $appointment->id,
            'channel' => ReminderChannel::Email,
            'scheduled_for' => $appointment->starts_at->copy()
                ->subMinutes(config()->integer('slotwise.reminder_offset_hours') * 60),
        ]);
    }
}

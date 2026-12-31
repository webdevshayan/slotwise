<?php

namespace App\Services\Availability;

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\AvailabilityException;
use App\Models\AvailabilityRule;
use App\Models\Service;
use App\Models\Staff;
use App\Models\Tenant;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;

/**
 * Availability computation shared by the slot list, dashboard and booking
 * validation (contracts/booking.md): weekly template → exception override →
 * booked blocks (+ their service buffer) subtracted → slot grid at
 * duration_min granularity; a slot is offerable only if
 * [t, t + duration + buffer] fits entirely inside a free interval; past and
 * beyond-horizon slots are dropped; output in tenant timezone.
 *
 * Deterministic and pure: same inputs, same output. The engine receives the
 * tenant explicitly (public booking page and dashboard callers both resolve
 * it first) and scopes every query to that tenant explicitly — it never
 * depends on ambient request state.
 */
final class AvailabilityEngine
{
    /** @return list<string> slot times in tenant timezone, e.g. "09:00" */
    public function slots(Tenant $tenant, Staff $staff, Service $service, CarbonImmutable $date): array
    {
        if ($this->beyondHorizon($tenant, $date)) {
            return [];
        }

        $windows = $this->windowsFor($tenant, $staff, $date);
        $blocks = $this->bookedBlocks($tenant, $staff, $date);
        $free = $this->subtractBlocks($windows, $blocks);

        return $this->grid($tenant, $free, $service);
    }

    /**
     * Weekly-template + exception windows for the date, horizon applied,
     * WITHOUT booked blocks subtracted. Booking validation (step 3 of
     * contracts/booking.md) uses this so an already-occupied instant stays
     * plausible pre-transaction and surfaces as SLOT_TAKEN (layer b), not
     * VALIDATION.
     *
     * @return list<Window>
     */
    public function windows(Tenant $tenant, Staff $staff, CarbonImmutable $date): array
    {
        if ($this->beyondHorizon($tenant, $date)) {
            return [];
        }

        return $this->windowsFor($tenant, $staff, $date);
    }

    private function beyondHorizon(Tenant $tenant, CarbonImmutable $date): bool
    {
        $horizon = Carbon::now($tenant->timezone)
            ->addDays(config()->integer('slotwise.booking_horizon_days'))
            ->endOfDay();

        $dayStart = Carbon::parse($date->format('Y-m-d'), $tenant->timezone)->startOfDay();

        return $dayStart->greaterThan($horizon);
    }

    /**
     * Weekly template window for the weekday, overridden by the date's
     * exception: is_off → empty; custom_window replaces the template.
     *
     * @return list<Window>
     */
    private function windowsFor(Tenant $tenant, Staff $staff, CarbonImmutable $date): array
    {
        $exception = AvailabilityException::withoutTenantScope()
            ->where('tenant_id', $tenant->id)
            ->where('staff_id', $staff->id)
            ->whereDate('date', $date->format('Y-m-d'))
            ->first();

        if ($exception !== null) {
            if ($exception->is_off) {
                return [];
            }

            if ($exception->custom_window !== null) {
                return $this->windowsFromPairs($tenant, $date, $exception->custom_window);
            }
        }

        $rule = AvailabilityRule::withoutTenantScope()
            ->where('tenant_id', $tenant->id)
            ->where('staff_id', $staff->id)
            ->where('weekday', $date->dayOfWeek)
            ->first();

        if ($rule === null) {
            return [];
        }

        $window = Window::forDate($date, $tenant->timezone, (string) $rule->start_time, (string) $rule->end_time);

        return $window === null ? [] : [$window];
    }

    /**
     * @param  array<int, array{start: string, end: string}>  $pairs
     * @return list<Window>
     */
    private function windowsFromPairs(Tenant $tenant, CarbonImmutable $date, array $pairs): array
    {
        $windows = [];

        foreach ($pairs as $pair) {
            $window = Window::forDate($date, $tenant->timezone, (string) $pair['start'], (string) $pair['end']);

            if ($window !== null) {
                $windows[] = $window;
            }
        }

        return $windows;
    }

    /**
     * Existing booked appointments as blocks [starts_at, ends_at + their
     * service buffer] (contracts/booking.md step 3).
     *
     * @return list<Window>
     */
    private function bookedBlocks(Tenant $tenant, Staff $staff, CarbonImmutable $date): array
    {
        $dayStart = Carbon::parse($date->format('Y-m-d'), $tenant->timezone)->startOfDay()->utc();
        $dayEnd = Carbon::parse($date->format('Y-m-d'), $tenant->timezone)->endOfDay()->utc();

        $appointments = Appointment::withoutTenantScope()
            ->where('tenant_id', $tenant->id)
            ->where('staff_id', $staff->id)
            ->where('status', AppointmentStatus::Booked)
            ->where('starts_at', '<', $dayEnd)
            ->where('ends_at', '>', $dayStart)
            ->with('service:id,buffer_min')
            ->get();

        $blocks = [];

        foreach ($appointments as $appointment) {
            $buffer = $appointment->service !== null ? $appointment->service->buffer_min : 0;
            $blockEnd = $appointment->ends_at->copy()->addMinutes($buffer);
            $blocks[] = new Window(CarbonImmutable::instance($appointment->starts_at), CarbonImmutable::instance($blockEnd));
        }

        return $blocks;
    }

    /**
     * Interval subtraction: each window minus all blocks, sorted.
     *
     * @param  list<Window>  $windows
     * @param  list<Window>  $blocks
     * @return list<Window>
     */
    private function subtractBlocks(array $windows, array $blocks): array
    {
        usort($blocks, fn (Window $a, Window $b): int => $a->start <=> $b->start);

        $free = [];

        foreach ($windows as $window) {
            $cursor = $window->start;

            foreach ($blocks as $block) {
                if ($block->end <= $cursor || $block->start >= $window->end) {
                    continue;
                }

                if ($block->start > $cursor) {
                    $free[] = new Window($cursor, $block->start);
                }

                $cursor = $block->end > $cursor ? $block->end : $cursor;

                if ($cursor >= $window->end) {
                    break;
                }
            }

            if ($cursor < $window->end) {
                $free[] = new Window($cursor, $window->end);
            }
        }

        return $free;
    }

    /**
     * Steps the slot grid across the free intervals at duration_min
     * granularity; the full [t, t+duration+buffer] span must fit the free
     * interval (buffer included on both sides of neighbours).
     *
     * @param  list<Window>  $free
     * @return list<string>
     */
    private function grid(Tenant $tenant, array $free, Service $service): array
    {
        $now = CarbonImmutable::instance(Carbon::now());
        $span = $service->duration_min + $service->buffer_min;
        $slots = [];

        foreach ($free as $window) {
            $slot = $window->start;

            while ($slot->diffInMinutes($window->end) >= $span) {
                if ($slot->greaterThan($now)) {
                    $slots[] = $slot->setTimezone($tenant->timezone)->format(
                        $slot->format('s') === '00' ? 'H:i' : 'H:i:s'
                    );
                }

                $slot = $slot->addMinutes($service->duration_min);
            }
        }

        return $slots;
    }
}

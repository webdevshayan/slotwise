<?php

namespace App\Services\Billing;

use App\Enums\TenantPlan;
use App\Exceptions\PlanLimitedException;
use App\Models\Tenant;
use Illuminate\Support\Carbon;

/**
 * Plan gating matrix enforcement (M9, contracts/billing.md). Reads
 * `tenants.plan` — the denormalized gating source of truth written only by
 * the webhook path — plus the trial window: a live trial grants
 * Starter-level features; an expired trial with no subscription degrades
 * to `none`. Caps live in config/slotwise.php billing.plans.
 *
 * Call sites: create-time checks (staff seat creation, new appointments),
 * the reminder dispatcher (remindersEnabled), and the public booking page
 * (publicBookingEnabled → banner + blocked bookings). Route-level guards
 * use App\Http\Middleware\EnsurePlanAllows.
 */
final class PlanGate
{
    public const CAPABILITY_STAFF_SEATS = 'staff_seats';

    public const CAPABILITY_APPOINTMENT_CAPACITY = 'appointment_capacity';

    /**
     * Capabilities assert() understands — keep in sync with the matrix.
     */
    private const CAPABILITIES = [
        self::CAPABILITY_STAFF_SEATS => 'staff seats',
        self::CAPABILITY_APPOINTMENT_CAPACITY => 'appointments this month',
    ];

    public static function effectivePlan(Tenant $tenant): TenantPlan
    {
        if ($tenant->plan !== TenantPlan::None) {
            return $tenant->plan;
        }

        // Trial grants Starter-level features (contracts/billing.md).
        return $tenant->trial_ends_at !== null && $tenant->trial_ends_at->isFuture()
            ? TenantPlan::Starter
            : TenantPlan::None;
    }

    public static function publicBookingEnabled(Tenant $tenant): bool
    {
        return self::effectivePlan($tenant) !== TenantPlan::None;
    }

    public static function remindersEnabled(Tenant $tenant): bool
    {
        return self::cap($tenant, 'reminders') === true;
    }

    public static function staffSeatAvailable(Tenant $tenant): bool
    {
        return self::withinCap($tenant->staff()->count(), self::capInt($tenant, 'staff_seats'));
    }

    public static function appointmentCapacityAvailable(Tenant $tenant): bool
    {
        // Monthly cap counts bookings CREATED in the current calendar month
        // (contracts/billing.md: "new bookings blocked at cap").
        $createdThisMonth = $tenant->appointments()
            ->where('created_at', '>=', Carbon::now()->startOfMonth())
            ->count();

        return self::withinCap($createdThisMonth, self::capInt($tenant, 'monthly_appointments'));
    }

    /**
     * @throws PlanLimitedException when the capability is gated off
     */
    public static function assert(Tenant $tenant, string $capability): void
    {
        if (! isset(self::CAPABILITIES[$capability])) {
            throw new \InvalidArgumentException(sprintf('Unknown plan capability "%s".', $capability));
        }

        $allowed = $capability === self::CAPABILITY_STAFF_SEATS
            ? self::staffSeatAvailable($tenant)
            : self::appointmentCapacityAvailable($tenant);

        if (! $allowed) {
            throw PlanLimitedException::forCapability(self::CAPABILITIES[$capability]);
        }
    }

    private static function withinCap(int $current, ?int $cap): bool
    {
        return $cap === null || $current < $cap;
    }

    /**
     * @return mixed bool for `reminders`, ?int for the caps
     */
    private static function cap(Tenant $tenant, string $key): mixed
    {
        return config('slotwise.billing.plans.'.self::effectivePlan($tenant)->value.'.'.$key);
    }

    /**
     * Integer cap for the plan; anything non-int (including null) reads as
     * unlimited per the config contract.
     */
    private static function capInt(Tenant $tenant, string $key): ?int
    {
        $cap = self::cap($tenant, $key);

        return is_int($cap) ? $cap : null;
    }
}

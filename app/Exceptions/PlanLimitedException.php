<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Plan gating blocked the action (M9, contracts/billing.md matrix) — rendered
 * as the 403 PLAN_LIMITED envelope (contracts/api.md). Thrown by
 * App\Services\Billing\PlanGate at create-time checks (staff seats, monthly
 * appointment capacity) and by App\Http\Middleware\EnsurePlanAllows on
 * route-level guards.
 */
final class PlanLimitedException extends RuntimeException
{
    public static function forCapability(string $capability): self
    {
        return new self(sprintf(
            'Your current plan does not allow this (%s). Upgrade on the billing page to continue.',
            $capability,
        ));
    }
}

<?php

namespace App\Http\Controllers;

use App\Models\Appointment;
use App\Models\Tenant;
use Illuminate\Support\Facades\URL;

/**
 * Signed client-facing links (contracts/tenancy.md signed-URL policy):
 * confirmation page with its cancel/reschedule actions. TTL comes from
 * config — never a magic literal in calling code.
 */
final class SignedLinks
{
    private function __construct() {}

    public static function confirmation(Tenant $tenant, Appointment $appointment): string
    {
        return self::signed('public.appointments.show', $tenant, $appointment);
    }

    public static function cancel(Tenant $tenant, Appointment $appointment): string
    {
        return self::signed('public.appointments.cancel', $tenant, $appointment);
    }

    public static function reschedule(Tenant $tenant, Appointment $appointment): string
    {
        return self::signed('public.appointments.reschedule', $tenant, $appointment);
    }

    private static function signed(string $route, Tenant $tenant, Appointment $appointment): string
    {
        return URL::temporarySignedRoute($route, self::expiry(), [
            'slug' => $tenant->slug,
            'appointment' => $appointment->id,
        ]);
    }

    private static function expiry(): \DateTimeInterface
    {
        return now()->addMinutes(config()->integer('slotwise.client_link_ttl_minutes'));
    }
}

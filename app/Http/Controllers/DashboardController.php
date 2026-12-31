<?php

namespace App\Http\Controllers;

use App\Models\Appointment;
use App\Models\Tenant;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Owner + staff dashboard (contracts/api.md GET /dashboard): today's
 * appointment list in the tenant timezone, tenant-scoped by
 * SetTenantContext. Component name stays 'Dashboard' — the foundation auth
 * suite asserts it.
 */
final class DashboardController extends Controller
{
    public function __invoke(Request $request): Response
    {
        $tenant = Tenant::query()->findOrFail(TenantContext::requiredId());
        $tenant->loadCount(['services', 'staff', 'clients', 'appointments']);

        return Inertia::render('Dashboard', [
            'tenant' => [
                'id' => $tenant->id,
                'name' => $tenant->name,
                'slug' => $tenant->slug,
                'plan' => $tenant->plan->value,
                'trial_ends_at' => $tenant->trial_ends_at?->toIso8601String(),
                'timezone' => $tenant->timezone,
            ],
            'counts' => [
                'services' => $tenant->services_count,
                'staff' => $tenant->staff_count,
                'clients' => $tenant->clients_count,
                'appointments' => $tenant->appointments_count,
            ],
            'today' => $this->todayList($tenant),
        ]);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function todayList(Tenant $tenant): array
    {
        $dayStart = Carbon::today($tenant->timezone)->startOfDay()->utc();
        $dayEnd = Carbon::today($tenant->timezone)->endOfDay()->utc();

        return Appointment::query()
            ->with(['service:id,name', 'staff:id,title', 'client:id,name'])
            ->where('starts_at', '>=', $dayStart)
            ->where('starts_at', '<', $dayEnd)
            ->orderBy('starts_at')
            ->get()
            ->map(fn (Appointment $a) => [
                'id' => $a->id,
                'status' => $a->status->value,
                'starts_at' => $a->starts_at->toIso8601String(),
                'ends_at' => $a->ends_at->toIso8601String(),
                'service_name' => $a->service?->name,
                'staff_title' => $a->staff?->title,
                'client_name' => $a->client?->name,
            ])
            ->all();
    }
}

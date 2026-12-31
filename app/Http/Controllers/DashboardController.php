<?php

namespace App\Http\Controllers;

use App\Models\Tenant;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

final class DashboardController extends Controller
{
    public function __invoke(Request $request): Response
    {
        $tenantId = TenantContext::requiredId();

        /** @var Tenant $tenant */
        $tenant = Tenant::query()->findOrFail($tenantId);
        $tenant->loadCount(['services', 'staff', 'clients', 'appointments']);

        return Inertia::render('Dashboard', [
            'tenant' => [
                'id' => $tenant->id,
                'name' => $tenant->name,
                'slug' => $tenant->slug,
                'plan' => $tenant->plan->value,
                'trial_ends_at' => $tenant->trial_ends_at?->toIso8601String(),
            ],
            'counts' => [
                'services' => $tenant->services_count,
                'staff' => $tenant->staff_count,
                'clients' => $tenant->clients_count,
                'appointments' => $tenant->appointments_count,
            ],
        ]);
    }
}

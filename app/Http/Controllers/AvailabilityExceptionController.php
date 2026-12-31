<?php

namespace App\Http\Controllers;

use App\Http\Requests\AvailabilityExceptionRequest;
use App\Models\AvailabilityException;
use App\Models\Staff;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\RedirectResponse;

/**
 * Per-date availability exceptions (contracts/api.md POST/DELETE
 * /staff/{id}/exceptions). Uniqueness per (tenant, staff, date) is validated
 * with a friendly 422 and backed by the composite unique index.
 */
final class AvailabilityExceptionController extends Controller
{
    public function store(AvailabilityExceptionRequest $request, Staff $staff): RedirectResponse
    {
        $tenantId = TenantContext::requiredId();

        $staff->availabilityExceptions()->create([
            'tenant_id' => $tenantId,
            'date' => $request->exceptionDate(),
            'is_off' => $request->isDayOff(),
            'custom_window' => $request->customWindow(),
        ]);

        return redirect()->route('staff.availability.show', ['staff' => $staff->id]);
    }

    public function destroy(Staff $staff, AvailabilityException $exception): RedirectResponse
    {
        $exception->delete();

        return redirect()->route('staff.availability.show', ['staff' => $staff->id]);
    }
}

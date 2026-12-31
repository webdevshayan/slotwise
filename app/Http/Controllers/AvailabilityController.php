<?php

namespace App\Http\Controllers;

use App\Http\Requests\AvailabilityRequest;
use App\Models\AvailabilityRule;
use App\Models\Staff;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Weekly availability template (contracts/api.md GET/PUT
 * /staff/{id}/availability). PUT replaces the whole template in one
 * transaction; the UNIQUE(tenant_id, staff_id, weekday) index plus the
 * request validation keep one window per weekday.
 */
final class AvailabilityController extends Controller
{
    public function show(Staff $staff): Response
    {
        $rules = AvailabilityRule::query()
            ->where('staff_id', $staff->id)
            ->orderBy('weekday')
            ->get(['id', 'weekday', 'start_time', 'end_time']);

        return Inertia::render('Staff/Availability', [
            'staff' => $staff->only(['id', 'title', 'color']),
            'rules' => $rules,
        ]);
    }

    public function update(AvailabilityRequest $request, Staff $staff): RedirectResponse
    {
        $tenantId = TenantContext::requiredId();

        DB::transaction(static function () use ($request, $staff, $tenantId): void {
            AvailabilityRule::query()->where('staff_id', $staff->id)->delete();

            foreach ($request->weeklyRules() as $row) {
                $staff->availabilityRules()->create($row + ['tenant_id' => $tenantId]);
            }
        });

        return redirect()->route('staff.availability.show', ['staff' => $staff->id]);
    }
}

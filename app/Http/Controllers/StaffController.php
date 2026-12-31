<?php

namespace App\Http\Controllers;

use App\Http\Requests\StaffRequest;
use App\Models\Staff;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Owner-scoped staff CRUD (contracts/api.md). `user_id` optionally links a
 * login account — validated same-tenant and once-per-tenant by
 * StaffRequest, backed by composite UNIQUE(tenant_id, user_id).
 */
final class StaffController extends Controller
{
    public function index(): Response
    {
        $staff = Staff::query()
            ->with('user:id,email')
            ->orderBy('title')
            ->get(['id', 'title', 'color', 'user_id']);

        return Inertia::render('Staff/Index', ['staff' => $staff]);
    }

    public function store(StaffRequest $request): RedirectResponse
    {
        $tenantId = TenantContext::requiredId();

        $person = Staff::query()->create([
            'tenant_id' => $tenantId,
            'title' => $request->staffTitle(),
            'color' => $request->staffColor(),
            'user_id' => $request->linkedUserId(),
        ]);

        return redirect()->route('staff.show', ['staff' => $person->id]);
    }

    public function show(Staff $staff): Response
    {
        return Inertia::render('Staff/Edit', ['staff' => $staff->only(['id', 'title', 'color', 'user_id'])]);
    }

    public function update(StaffRequest $request, Staff $staff): RedirectResponse
    {
        $staff->update([
            'title' => $request->staffTitle(),
            'color' => $request->staffColor(),
            'user_id' => $request->linkedUserId(),
        ]);

        return redirect()->route('staff.index');
    }

    public function destroy(Staff $staff): RedirectResponse
    {
        $this->assertNoAppointments($staff);

        $staff->delete();

        return redirect()->route('staff.index');
    }

    /**
     * Appointments reference staff members; a staff member with a history
     * cannot be deleted (friendly 422 instead of a DB-level failure).
     */
    private function assertNoAppointments(Staff $staff): void
    {
        if ($staff->appointments()->exists()) {
            throw ValidationException::withMessages([
                'staff' => 'This staff member has appointments and cannot be deleted.',
            ]);
        }
    }
}

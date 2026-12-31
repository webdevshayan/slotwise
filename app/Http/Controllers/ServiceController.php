<?php

namespace App\Http\Controllers;

use App\Http\Requests\ServiceRequest;
use App\Models\Service;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Owner-scoped service CRUD (contracts/api.md). Route model binding runs
 * under the tenant global scope, so a foreign id 404s like a missing one.
 */
final class ServiceController extends Controller
{
    public function index(): Response
    {
        $services = Service::query()->orderBy('name')->get(['id', 'name', 'duration_min', 'price', 'buffer_min']);

        return Inertia::render('Services/Index', ['services' => $services]);
    }

    public function store(ServiceRequest $request): RedirectResponse
    {
        $tenantId = TenantContext::requiredId();

        Service::query()->create([
            'tenant_id' => $tenantId,
            'name' => $request->serviceName(),
            'duration_min' => $request->durationMin(),
            'price' => $request->price(),
            'buffer_min' => $request->bufferMin(),
        ]);

        return redirect()->route('services.index');
    }

    public function show(Service $service): Response
    {
        return Inertia::render('Services/Edit', ['service' => $service->only(['id', 'name', 'duration_min', 'price', 'buffer_min'])]);
    }

    public function update(ServiceRequest $request, Service $service): RedirectResponse
    {
        $service->update([
            'name' => $request->serviceName(),
            'duration_min' => $request->durationMin(),
            'price' => $request->price(),
            'buffer_min' => $request->bufferMin(),
        ]);

        return redirect()->route('services.index');
    }

    public function destroy(Service $service): RedirectResponse
    {
        $this->assertNoAppointments($service);

        $service->delete();

        return redirect()->route('services.index');
    }

    /**
     * Appointments FK-reference services; deleting a booked service would
     * break history, so it is rejected with a friendly 422 instead of a
     * DB-level failure.
     */
    private function assertNoAppointments(Service $service): void
    {
        if ($service->appointments()->exists()) {
            throw ValidationException::withMessages([
                'service' => 'This service has appointments and cannot be deleted.',
            ]);
        }
    }
}

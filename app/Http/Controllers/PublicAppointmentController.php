<?php

namespace App\Http\Controllers;

use App\Enums\AppointmentStatus;
use App\Http\Requests\RescheduleRequest;
use App\Models\Appointment;
use App\Models\Tenant;
use App\Services\Booking\AppointmentLifecycle;
use App\Services\Booking\BookingActor;
use App\Services\Booking\BookingService;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Client-facing signed flows (contracts/api.md public routes): the signed
 * confirmation page with cancel/reschedule actions, and the signed POSTs.
 * No client login in scope — the signature is the auth; cross-tenant ids
 * 404 via the tenant-scoped route binding (contracts/tenancy.md row 15).
 */
final class PublicAppointmentController extends Controller
{
    public function __construct(
        private readonly AppointmentLifecycle $lifecycle,
        private readonly BookingService $booking,
    ) {}

    public function show(string $slug, Appointment $appointment): Response
    {
        $tenant = $this->tenant();
        $appointment->load(['service:id,name,duration_min', 'staff:id,title', 'client:id,name']);

        return Inertia::render('Public/Confirmation', [
            'tenant' => $tenant->only(['name', 'slug', 'timezone']),
            'appointment' => $this->appointmentProps($appointment),
            'cancelUrl' => SignedLinks::cancel($tenant, $appointment),
            'rescheduleUrl' => SignedLinks::reschedule($tenant, $appointment),
            'slotsUrl' => route('public.booking.slots', ['slug' => $slug]),
        ]);
    }

    public function cancel(string $slug, Appointment $appointment): RedirectResponse
    {
        $this->lifecycle->transition($appointment, AppointmentStatus::Cancelled, BookingActor::publicClient());

        return redirect()->to(SignedLinks::confirmation($this->tenant(), $appointment), 303);
    }

    public function reschedule(RescheduleRequest $request, string $slug, Appointment $appointment): RedirectResponse
    {
        $tenant = $this->tenant();
        $start = $this->booking->resolveStart($tenant, $request->startsAt());

        $this->lifecycle->reschedule($appointment, $start, BookingActor::publicClient());

        return redirect()->to(SignedLinks::confirmation($tenant, $appointment), 303);
    }

    /**
     * @return array<string, mixed>
     */
    private function appointmentProps(Appointment $appointment): array
    {
        return [
            'id' => $appointment->id,
            'status' => $appointment->status->value,
            'starts_at' => $appointment->starts_at->format('Y-m-d\TH:i:sP'),
            'service_id' => $appointment->service_id,
            'staff_id' => $appointment->staff_id,
            'service_name' => $appointment->service?->name,
            'staff_title' => $appointment->staff?->title,
            'client_name' => $appointment->client?->name,
        ];
    }

    private function tenant(): Tenant
    {
        return Tenant::query()->findOrFail(TenantContext::requiredId());
    }
}

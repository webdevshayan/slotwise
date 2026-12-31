<?php

namespace App\Http\Controllers;

use App\Enums\AppointmentStatus;
use App\Http\Requests\DashboardBookingRequest;
use App\Http\Requests\RescheduleRequest;
use App\Models\Appointment;
use App\Models\Client;
use App\Models\Service;
use App\Models\Staff;
use App\Models\Tenant;
use App\Services\Booking\AppointmentLifecycle;
use App\Services\Booking\BookingActor;
use App\Services\Booking\BookingService;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Dashboard appointment routes (contracts/api.md app routes): filtered
 * list, dashboard booking (SLOT_TAKEN path identical to public), and the
 * lifecycle transitions — all state changes audited by AppointmentLifecycle.
 */
final class AppointmentController extends Controller
{
    public function __construct(
        private readonly BookingService $booking,
        private readonly AppointmentLifecycle $lifecycle,
    ) {}

    public function index(Request $request): Response
    {
        $filters = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'staff_id' => ['nullable', 'integer'],
            'status' => ['nullable', 'in:'.implode(',', array_column(AppointmentStatus::cases(), 'value'))],
        ]);

        $appointments = Appointment::query()
            ->with(['service:id,name', 'staff:id,title', 'client:id,name'])
            ->when($filters['from'] ?? null, fn (Builder $q): Builder => $q->where('starts_at', '>=', $this->dayBound($request->string('from')->toString(), true)))
            ->when($filters['to'] ?? null, fn (Builder $q): Builder => $q->where('starts_at', '<=', $this->dayBound($request->string('to')->toString(), false)))
            ->when($request->integer('staff_id') > 0, fn (Builder $q): Builder => $q->where('staff_id', $request->integer('staff_id')))
            ->when($filters['status'] ?? null, fn (Builder $q): Builder => $q->where('status', $request->string('status')->toString()))
            ->orderBy('starts_at')
            ->paginate(config()->integer('slotwise.appointments_page_size'))
            ->withQueryString()
            ->through(fn (Appointment $a): array => $this->appointmentProps($a));

        return Inertia::render('Dashboard/Appointments/Index', [
            'appointments' => $appointments,
            'filters' => $filters,
        ]);
    }

    public function store(DashboardBookingRequest $request): JsonResponse|RedirectResponse
    {
        $tenant = $this->tenant();
        $service = Service::query()->findOrFail($request->integer('service_id'));
        $staff = Staff::query()->findOrFail($request->integer('staff_id'));
        $start = $this->booking->resolveStart($tenant, $request->string('starts_at')->toString());

        $outcome = $this->booking->book(
            $tenant,
            $service,
            $staff,
            $start,
            $request->clientPayload(),
            $this->actor($request),
            $this->existingClient($request),
        );

        if ($request->header('X-Inertia') !== null) {
            return redirect()->route('appointments.index', [], 303);
        }

        return response()->json(['appointment_id' => $outcome->appointment->id], 201);
    }

    public function reschedule(RescheduleRequest $request, Appointment $appointment): RedirectResponse
    {
        $start = $this->booking->resolveStart($this->tenant(), $request->startsAt());

        $this->lifecycle->reschedule($appointment, $start, $this->actor($request));

        return redirect()->route('appointments.index', [], 303);
    }

    public function cancel(Request $request, Appointment $appointment): RedirectResponse
    {
        $this->lifecycle->transition($appointment, AppointmentStatus::Cancelled, $this->actor($request));

        return redirect()->route('appointments.index', [], 303);
    }

    public function complete(Request $request, Appointment $appointment): RedirectResponse
    {
        $this->lifecycle->transition($appointment, AppointmentStatus::Done, $this->actor($request));

        return redirect()->route('appointments.index', [], 303);
    }

    public function noShow(Request $request, Appointment $appointment): RedirectResponse
    {
        $this->lifecycle->transition($appointment, AppointmentStatus::NoShow, $this->actor($request));

        return redirect()->route('appointments.index', [], 303);
    }

    /**
     * Y-m-d in the tenant timezone → UTC instant at the day's start or end.
     */
    private function dayBound(string $date, bool $startOfDay): Carbon
    {
        $tenantTimezone = $this->tenant()->timezone;
        $bound = Carbon::parse($date, $tenantTimezone);

        return $startOfDay ? $bound->startOfDay()->utc() : $bound->endOfDay()->utc();
    }

    private function existingClient(DashboardBookingRequest $request): ?Client
    {
        if ($request->integer('client_id') > 0) {
            return Client::query()->findOrFail($request->integer('client_id'));
        }

        return null;
    }

    private function actor(Request $request): BookingActor
    {
        $user = $request->user();

        if ($user === null) {
            abort(401, 'Authentication required.');
        }

        return BookingActor::fromUser($user);
    }

    /**
     * @return array<string, mixed>
     */
    private function appointmentProps(Appointment $appointment): array
    {
        return [
            'id' => $appointment->id,
            'status' => $appointment->status->value,
            'source' => $appointment->source->value,
            'starts_at' => $appointment->starts_at->toIso8601String(),
            'ends_at' => $appointment->ends_at->toIso8601String(),
            'service_name' => $appointment->service?->name,
            'staff_title' => $appointment->staff?->title,
            'client_name' => $appointment->client?->name,
            'canTransition' => $appointment->status->canTransitionTo(AppointmentStatus::Cancelled),
        ];
    }

    private function tenant(): Tenant
    {
        return Tenant::query()->findOrFail(TenantContext::requiredId());
    }
}

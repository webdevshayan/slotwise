<?php

namespace App\Http\Controllers;

use App\Http\Requests\PublicBookingRequest;
use App\Models\Service;
use App\Models\Staff;
use App\Models\Tenant;
use App\Services\Availability\AvailabilityEngine;
use App\Services\Booking\BookingActor;
use App\Services\Booking\BookingService;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Public booking flow (contracts/api.md public routes): the /{slug} page,
 * the slot list JSON, and POST /{slug}/book. The tenant is resolved by the
 * tenant.slug middleware before any of these run; unknown slug 404s there.
 */
final class PublicBookingController extends Controller
{
    public function __construct(private readonly BookingService $booking, private readonly AvailabilityEngine $engine) {}

    /**
     * The tenant page: a fallback route, so the slug comes from the request
     * path (the route has no parameters by design — it can never shadow
     * literal app routes).
     */
    public function show(Request $request): Response
    {
        $slug = (string) strtok($request->path(), '/');
        $tenant = $this->tenant();

        return Inertia::render('Public/Booking', [
            'tenant' => $tenant->only(['name', 'slug', 'timezone']),
            'services' => $tenant->services()->orderBy('name')->get(['id', 'name', 'duration_min', 'price']),
            'staff' => $tenant->staff()->orderBy('title')->get(['id', 'title', 'color']),
            'slotsUrl' => route('public.booking.slots', ['slug' => $slug]),
            'bookUrl' => route('public.booking.store', ['slug' => $slug]),
        ]);
    }

    public function slots(Request $request, string $slug): JsonResponse
    {
        $request->validate([
            'service_id' => ['required', 'integer'],
            'staff_id' => ['required', 'integer'],
            'date' => ['required', 'date_format:Y-m-d'],
        ]);

        $tenant = $this->tenant();
        $service = Service::query()->findOrFail($request->integer('service_id'));
        $staff = Staff::query()->findOrFail($request->integer('staff_id'));
        $date = CarbonImmutable::parse($request->string('date')->toString());

        return response()->json([
            'slots' => $this->engine->slots($tenant, $staff, $service, $date),
        ]);
    }

    public function store(PublicBookingRequest $request, string $slug): JsonResponse|RedirectResponse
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
            BookingActor::publicClient(),
        );

        $confirmUrl = SignedLinks::confirmation($tenant, $outcome->appointment);

        if ($request->header('X-Inertia') !== null) {
            return redirect()->to($confirmUrl, 303);
        }

        return response()->json([
            'appointment_id' => $outcome->appointment->id,
            'confirm_url' => $confirmUrl,
        ], 201);
    }

    private function tenant(): Tenant
    {
        return Tenant::query()->findOrFail(TenantContext::requiredId());
    }
}

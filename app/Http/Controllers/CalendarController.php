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
 * Week calendar (contracts/api.md GET /calendar?week=): 0 = the current
 * week, positive offsets page forward. Day bounds are computed in the
 * tenant timezone so "a week" means the tenant's week, and appointment
 * rows (stored UTC) are matched via their UTC equivalents.
 */
final class CalendarController extends Controller
{
    public function __invoke(Request $request): Response
    {
        $request->validate([
            'week' => ['nullable', 'integer', 'min:0', 'max:52'],
        ]);

        $tenant = $this->tenant();
        $week = $request->integer('week');
        $weekStart = Carbon::now($tenant->timezone)->startOfWeek()->addWeeks($week);

        return Inertia::render('Dashboard/Calendar', [
            'week' => $week,
            'weekStart' => $weekStart->format('Y-m-d'),
            'weekEnd' => $weekStart->copy()->addDays(6)->format('Y-m-d'),
            'days' => $this->days($tenant, $weekStart),
            'prevWeekUrl' => $week > 0 ? route('calendar', ['week' => $week - 1]) : null,
            'nextWeekUrl' => route('calendar', ['week' => $week + 1]),
        ]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function days(Tenant $tenant, Carbon $weekStart): array
    {
        $days = [];

        for ($offset = 0; $offset < 7; $offset++) {
            $dayStart = $weekStart->copy()->addDays($offset)->startOfDay();
            $dayEnd = $dayStart->copy()->endOfDay();

            $appointments = Appointment::query()
                ->with(['service:id,name', 'staff:id,title', 'client:id,name'])
                ->where('starts_at', '>=', $dayStart->utc())
                ->where('starts_at', '<', $dayEnd->utc())
                ->orderBy('starts_at')
                ->get()
                ->map(fn (Appointment $a) => [
                    'id' => $a->id,
                    'status' => $a->status->value,
                    'starts_at' => $a->starts_at->toIso8601String(),
                    'service_name' => $a->service?->name,
                    'staff_title' => $a->staff?->title,
                    'client_name' => $a->client?->name,
                ]);

            $days[] = [
                'date' => $dayStart->format('Y-m-d'),
                'label' => $dayStart->format('D j M'),
                'appointments' => $appointments,
            ];
        }

        return $days;
    }

    private function tenant(): Tenant
    {
        return Tenant::query()->findOrFail(TenantContext::requiredId());
    }
}

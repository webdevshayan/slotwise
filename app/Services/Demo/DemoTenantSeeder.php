<?php

namespace App\Services\Demo;

use App\Models\Client;
use App\Models\Service;
use App\Models\Staff;
use App\Models\Tenant;
use Illuminate\Support\Carbon;

/**
 * Seeds the demo dataset a new tenant lands on after the onboarding wizard
 * (plan.md M1): services, staff, weekly availability, sample clients and a
 * few future appointments. Re-running replaces the tenant's demo data.
 */
final class DemoTenantSeeder
{
    /** @var list<array{name: string, duration_min: int, price: int, buffer_min: int}> */
    private const SERVICES = [
        ['name' => 'Classic Haircut', 'duration_min' => 30, 'price' => 2500, 'buffer_min' => 10],
        ['name' => 'Full Colour', 'duration_min' => 120, 'price' => 9500, 'buffer_min' => 20],
        ['name' => 'Beard Trim', 'duration_min' => 15, 'price' => 1200, 'buffer_min' => 5],
    ];

    /** @var list<array{title: string, color: string, days: array<int, int>, window: array{start: string, end: string}, saturday: array{start: string, end: string}|null}> */
    private const STAFF = [
        [
            'title' => 'Alex Rivera', 'color' => '#6366f1',
            'days' => [1, 2, 3, 4, 5, 6], 'window' => ['start' => '09:00:00', 'end' => '17:00:00'],
            'saturday' => null,
        ],
        [
            'title' => 'Sam Chen', 'color' => '#10b981',
            'days' => [1, 2, 3, 4, 5], 'window' => ['start' => '10:00:00', 'end' => '18:00:00'],
            'saturday' => ['start' => '10:00:00', 'end' => '14:00:00'],
        ],
    ];

    /** @var list<array{name: string, email: string}> */
    private const CLIENTS = [
        ['name' => 'Maya Patel', 'email' => 'maya@example.com'],
        ['name' => 'Leo Grant', 'email' => 'leo@example.com'],
    ];

    /** @var list<array{staff: int, client: int, service: int, day_offset: int, time: string}> */
    private const APPOINTMENTS = [
        ['staff' => 0, 'client' => 0, 'service' => 0, 'day_offset' => 1, 'time' => '10:00:00'],
        ['staff' => 1, 'client' => 1, 'service' => 1, 'day_offset' => 1, 'time' => '11:00:00'],
        ['staff' => 0, 'client' => 1, 'service' => 2, 'day_offset' => 2, 'time' => '13:30:00'],
        ['staff' => 1, 'client' => 0, 'service' => 0, 'day_offset' => 3, 'time' => '15:00:00'],
    ];

    /** Test hook: invoked mid-seed so tests can prove transactional rollback. */
    private static ?\Closure $midSeedFailure = null;

    public static function testFailurePoint(\Closure $failure): void
    {
        self::$midSeedFailure = $failure;
    }

    public static function clearFailurePoint(): void
    {
        self::$midSeedFailure = null;
    }

    public function seed(Tenant $tenant): void
    {
        $this->reset($tenant);

        $services = $this->seedServices($tenant);
        $staff = $this->seedStaff($tenant);
        $clients = $this->seedClients($tenant);

        if (self::$midSeedFailure !== null) {
            (self::$midSeedFailure)();
        }

        $this->seedAppointments($tenant, $services, $staff, $clients);
    }

    private function reset(Tenant $tenant): void
    {
        $tenant->appointments()->delete();
        $tenant->clients()->delete();
        $tenant->services()->delete();
        $tenant->staff()->delete();
    }

    /**
     * @return list<Service>
     */
    private function seedServices(Tenant $tenant): array
    {
        $services = [];

        foreach (self::SERVICES as $service) {
            $services[] = $tenant->services()->create($service);
        }

        return $services;
    }

    /**
     * @return list<Staff>
     */
    private function seedStaff(Tenant $tenant): array
    {
        $staff = [];

        foreach (self::STAFF as $member) {
            $person = $tenant->staff()->create([
                'title' => $member['title'],
                'color' => $member['color'],
            ]);

            $this->seedAvailability($person, $member['days'], $member['window']);
            if ($member['saturday'] !== null) {
                $this->seedAvailability($person, [6], $member['saturday']);
            }

            $staff[] = $person;
        }

        return $staff;
    }

    /**
     * @return list<Client>
     */
    private function seedClients(Tenant $tenant): array
    {
        $clients = [];

        foreach (self::CLIENTS as $client) {
            $clients[] = $tenant->clients()->create($client);
        }

        return $clients;
    }

    /**
     * @param  array<int, int>  $weekdays
     * @param  array{start: string, end: string}  $window
     */
    private function seedAvailability(Staff $person, array $weekdays, array $window): void
    {
        foreach ($weekdays as $weekday) {
            $person->availabilityRules()->create([
                'tenant_id' => $person->tenant_id,
                'weekday' => $weekday,
                'start_time' => $window['start'],
                'end_time' => $window['end'],
            ]);
        }
    }

    /**
     * @param  list<Service>  $services
     * @param  list<Staff>  $staff
     * @param  list<Client>  $clients
     */
    private function seedAppointments(Tenant $tenant, array $services, array $staff, array $clients): void
    {
        foreach (self::APPOINTMENTS as $plan) {
            $startsAt = Carbon::now($tenant->timezone)
                ->addDays($plan['day_offset'])
                ->setTimeFromTimeString($plan['time'])
                ->utc();

            $tenant->appointments()->create([
                'staff_id' => $staff[$plan['staff']]->id,
                'service_id' => $services[$plan['service']]->id,
                'client_id' => $clients[$plan['client']]->id,
                'starts_at' => $startsAt,
                'ends_at' => $startsAt->copy()->addMinutes($services[$plan['service']]->duration_min),
                'source' => 'system',
            ]);
        }
    }
}

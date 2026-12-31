<?php

use App\Enums\UserRole;
use App\Models\Client;
use App\Models\Service;
use App\Models\Staff;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Demo\DemoTenantSeeder;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

afterEach(function (): void {
    TenantContext::forget();
});

function registrationPayload(array $overrides = []): array
{
    return array_merge([
        'tenant_name' => "Shayan's Salon",
        'slug' => null,
        'name' => 'Shayan Ali',
        'email' => 'owner@salon.test',
        'password' => 'correct-horse-battery',
    ], $overrides);
}

test('the register page renders for guests', function (): void {
    $response = $this->get('/register');

    $response->assertOk();
    $response->assertInertia(fn ($page) => $page->component('Auth/Register'));
});

test('authenticated users are redirected away from the register page', function (): void {
    $tenant = Tenant::factory()->create();
    $user = User::factory()->for($tenant)->owner()->create();

    $this->actingAs($user)->get('/register')->assertRedirect(route('dashboard'));
});

test('register creates tenant, owner, trial and demo seed atomically', function (): void {
    $before = Carbon::now();

    $response = $this->post('/register', registrationPayload());

    $response->assertRedirect(route('dashboard'));

    $tenant = Tenant::query()->where('slug', 'shayans-salon')->firstOrFail();
    expect($tenant->name)->toBe("Shayan's Salon")
        ->and($tenant->plan->value)->toBe('none')
        ->and($tenant->timezone)->toBe('UTC')
        ->and($tenant->currency)->toBe('usd')
        ->and($tenant->trial_ends_at)->toBeInstanceOf(Carbon::class)
        ->and($tenant->trial_ends_at->between(
            $before->copy()->addDays(14)->subMinute(),
            $before->copy()->addDays(14)->addMinute(),
        ))->toBeTrue();

    $owner = $tenant->users()->firstOrFail();
    expect($owner->name)->toBe('Shayan Ali')
        ->and($owner->email)->toBe('owner@salon.test')
        ->and($owner->role)->toBe(UserRole::Owner)
        ->and($owner->password)->toStartWith('$2y$12$')
        ->and(auth()->id())->toBe($owner->id);

    TenantContext::set($tenant->id);

    expect($tenant->services()->count())->toBe(config('slotwise.demo.service_count'))
        ->and($tenant->staff()->count())->toBe(config('slotwise.demo.staff_count'))
        ->and($tenant->clients()->count())->toBe(config('slotwise.demo.client_count'))
        ->and($tenant->appointments()->count())->toBe(config('slotwise.demo.appointment_count'))
        ->and(DB::table('availability_rules')->where('tenant_id', $tenant->id)->count())->toBeGreaterThan(0);
});

test('demo appointments live in the future and carry the system source', function (): void {
    $this->post('/register', registrationPayload());

    $tenant = Tenant::query()->where('slug', 'shayans-salon')->firstOrFail();
    TenantContext::set($tenant->id);
    $appointments = $tenant->appointments()->orderBy('starts_at')->get();

    expect($appointments)->toHaveCount(config('slotwise.demo.appointment_count'));

    foreach ($appointments as $appointment) {
        expect($appointment->starts_at->isFuture())->toBeTrue()
            ->and($appointment->ends_at->greaterThan($appointment->starts_at))->toBeTrue()
            ->and($appointment->source->value)->toBe('system');
    }
});

test('the slug is derived from the tenant name and collision-suffixed', function (): void {
    $this->post('/register', registrationPayload(['tenant_name' => 'Bright Cuts!']));
    $this->post('/logout');
    $this->post('/register', registrationPayload([
        'tenant_name' => 'Bright Cuts & Co',
        'email' => 'second-owner@salon.test',
    ]));

    $slugs = Tenant::query()->where('slug', 'like', 'bright-cuts%')->orderBy('id')->pluck('slug');

    expect($slugs)->toHaveCount(2)->and($slugs[0])->toBe('bright-cuts');
});

test('a reserved requested slug is rejected with a friendly error', function (): void {
    $response = $this->post('/register', registrationPayload(['slug' => 'admin']));

    $response->assertSessionHasErrors(['slug']);
    expect(Tenant::query()->count())->toBe(0);
});

test('slug format is validated', function (): void {
    $response = $this->post('/register', registrationPayload(['slug' => 'Bad_Slug!']));

    $response->assertSessionHasErrors(['slug']);
    expect(Tenant::query()->count())->toBe(0);
});

test('registration validates required fields', function (): void {
    $response = $this->post('/register', []);

    $response->assertSessionHasErrors(['tenant_name', 'name', 'email', 'password']);
});

test('a duplicate owner email is rejected without creating anything', function (): void {
    $this->post('/register', registrationPayload());
    $this->post('/logout');

    $response = $this->post('/register', registrationPayload([
        'email' => 'owner@salon.test',
        'slug' => 'other-salon',
    ]));

    $response->assertSessionHasErrors(['email']);
    expect(Tenant::query()->count())->toBe(1)
        ->and(User::withoutTenantScope()->count())->toBe(1);
});

test('any failure during provisioning rolls the whole transaction back', function (): void {
    DemoTenantSeeder::testFailurePoint(static function (): void {
        throw new RuntimeException('simulated seed failure');
    });

    try {
        $this->post('/register', registrationPayload());
    } finally {
        DemoTenantSeeder::clearFailurePoint();
    }

    expect(Tenant::query()->count())->toBe(0)
        ->and(User::withoutTenantScope()->count())->toBe(0)
        ->and(Service::withoutTenantScope()->count())->toBe(0)
        ->and(Client::withoutTenantScope()->count())->toBe(0)
        ->and(Staff::withoutTenantScope()->count())->toBe(0);
});

test('register is rate limited to ten attempts per minute per IP', function (): void {
    foreach (range(1, 10) as $attempt) {
        $response = $this->post('/register', registrationPayload([
            'email' => "owner-{$attempt}@salon.test",
            'slug' => "salon-{$attempt}",
        ]));
        expect($response->status())->toBe(302);
    }

    $this->post('/register', registrationPayload([
        'email' => 'owner-11@salon.test',
        'slug' => 'salon-11',
    ]))->assertStatus(429);
});

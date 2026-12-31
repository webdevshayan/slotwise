<?php

use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\Hash;

function loginPayload(array $overrides = []): array
{
    return array_merge([
        'email' => 'owner@salon.test',
        'password' => 'sup3r-secret-pass',
    ], $overrides);
}

test('the login page renders for guests', function (): void {
    $this->get('/login')
        ->assertOk()
        ->assertInertia(fn ($page) => $page->component('Auth/Login'));
});

test('login with valid credentials lands on the dashboard', function (): void {
    $tenant = Tenant::factory()->create(['slug' => 'login-salon']);
    $user = User::factory()->for($tenant)->owner()->create([
        'email' => 'owner@salon.test',
        'password' => 'sup3r-secret-pass',
    ]);

    $response = $this->followingRedirects()->post('/login', loginPayload());

    $response->assertOk();
    $response->assertInertia(fn ($page) => $page->component('Dashboard')->where('tenant.slug', 'login-salon'));
    expect(auth()->id())->toBe($user->id);
});

test('login rotates the session id', function (): void {
    $tenant = Tenant::factory()->create();
    User::factory()->for($tenant)->owner()->create(loginPayload());

    $this->get('/login');
    $idBefore = session()->getId();

    $this->post('/login', loginPayload());
    $idAfter = session()->getId();

    expect($idAfter)->not->toBe($idBefore);
});

test('logout rotates the session id again', function (): void {
    $tenant = Tenant::factory()->create();
    $user = User::factory()->for($tenant)->owner()->create(loginPayload());

    $this->actingAs($user)->get('/dashboard');
    $idBefore = session()->getId();

    $this->post('/logout');

    expect(session()->getId())->not->toBe($idBefore)
        ->and(auth()->id())->toBeNull();
});

test('wrong password redirects back with a friendly error', function (): void {
    $tenant = Tenant::factory()->create();
    User::factory()->for($tenant)->owner()->create(['email' => 'owner@salon.test']);

    $response = $this->post('/login', loginPayload(['password' => 'nope-nope-nope']));

    $response->assertRedirect();
    $response->assertSessionHasErrors(['email' => 'These credentials do not match our records.']);
});

test('unknown email is rejected the same way as a wrong password', function (): void {
    $response = $this->post('/login', loginPayload(['email' => 'ghost@salon.test']));

    $response->assertRedirect();
    $response->assertSessionHasErrors(['email']);
});

test('login is rate limited to ten attempts per minute per IP', function (): void {
    $tenant = Tenant::factory()->create();
    User::factory()->for($tenant)->owner()->create(['email' => 'owner@salon.test']);

    foreach (range(1, 10) as $attempt) {
        $this->post('/login', loginPayload(['password' => "wrong-{$attempt}"]));
    }

    $response = $this->postJson('/login', loginPayload(['password' => 'wrong-11']));

    $response->assertStatus(429);
    expect($response->json('code'))->toBe('RATE_LIMITED')
        ->and($response->headers->get('Retry-After'))->not->toBeNull();
});

test('app password hashing uses a bcrypt cost of at least 12', function (): void {
    $hash = Hash::make('some-login-password');

    preg_match('/^\$2y\$(\d+)\$/', $hash, $matches);

    expect(config('hashing.bcrypt.rounds'))->toBeGreaterThanOrEqual(12)
        ->and((int) $matches[1])->toBeGreaterThanOrEqual(12);
});

test('emails are normalized to lowercase for login', function (): void {
    $tenant = Tenant::factory()->create();
    $user = User::factory()->for($tenant)->owner()->create([
        'email' => 'owner@salon.test',
        'password' => 'sup3r-secret-pass',
    ]);

    $this->post('/login', loginPayload(['email' => 'OWNER@SALON.TEST']));

    expect(auth()->id())->toBe($user->id);
});

test('session cookies ship the hardened defaults', function (): void {
    expect(config('session.http_only'))->toBeTrue()
        ->and(config('session.same_site'))->toBe('lax');
});

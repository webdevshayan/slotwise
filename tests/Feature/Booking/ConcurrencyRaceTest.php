<?php

use App\Models\Appointment;
use App\Models\AvailabilityRule;
use App\Models\Client;
use App\Models\Reminder;
use App\Models\Service;
use App\Models\Staff;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;

/**
 * M5 concurrency gate (contracts/booking.md): ≥20 REAL parallel booking
 * attempts for the SAME slot over real HTTP — `artisan serve` with
 * PHP_CLI_SERVER_WORKERS=8 — asserting exactly one success, a friendly
 * SLOT_TAKEN for every loser, zero 500s and exactly one appointment row.
 *
 * The server runs against its own throwaway sqlite FILE database (the
 * :memory: test db cannot be shared across processes). The booking domain's
 * sqlite single-writer gate serializes the transactions; the composite
 * unique index is the dialect-independent backstop.
 */
beforeEach(function (): void {
    $this->dbPath = storage_path('framework/race-'.getmypid().'-'.uniqid().'.sqlite');
    $this->originalDbConfig = config('database.connections.sqlite');

    // Swap the default connection's PDO onto a throwaway file database —
    // WITHOUT purging: RefreshDatabase began its per-test transaction on
    // this connection object, and its teardown rolls that same object back,
    // so the object (and its transaction counter) must survive the test.
    config(['database.connections.sqlite.database' => $this->dbPath]);
    $connection = DB::connection();
    $connection->disconnect();

    $pdo = new PDO('sqlite:'.$this->dbPath, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdo->exec('pragma busy_timeout = 15000');
    $connection->setPdo($pdo);

    Artisan::call('migrate', ['--force' => true]);

    $tenant = Tenant::factory()->create(['slug' => 'race-salon', 'timezone' => 'UTC']);
    $this->service = Service::factory()->for($tenant)->create([
        'name' => 'Race Consult', 'duration_min' => 30, 'buffer_min' => 0, 'price' => 1000,
    ]);
    $this->staff = Staff::factory()->for($tenant)->create(['title' => 'Ada']);

    AvailabilityRule::factory()->for($tenant)->for($this->staff)->create([
        'weekday' => bookingDay()->dayOfWeek,
        'start_time' => '09:00:00',
        'end_time' => '17:00:00',
    ]);
    $this->tenant = $tenant;
});

afterEach(function (): void {
    if (isset($this->server) && $this->server->isRunning()) {
        $this->server->stop(2);
    }

    foreach (['', '-wal', '-shm'] as $suffix) {
        @unlink($this->dbPath.$suffix);
    }

    config(['database.connections.sqlite' => $this->originalDbConfig]);

    // The disconnect() in beforeEach zeroed the connection's transaction
    // counter, so the framework teardown can no longer roll the cached
    // in-memory PDO's open transaction back — close it here instead. The
    // next test re-runs migrate:fresh on the (schema-intact) cached PDO and
    // continues normally.
    $cachedPdo = RefreshDatabaseState::$inMemoryConnections['sqlite'] ?? null;

    if ($cachedPdo !== null && $cachedPdo->inTransaction()) {
        $cachedPdo->rollBack();
    }

    DB::connection()->setPdo($cachedPdo ?? DB::connection()->getPdo());
});

function startRaceServer(string $dbPath, int $port): Process
{
    // Direct `php -S` (exactly what `artisan serve` runs under the hood:
    // same cwd = public_path(), same router). No artisan wrapper means the
    // spawned server is the process the test stops, so it cannot orphan
    // with the run's output pipes still open.
    $server = new Process(
        [PHP_BINARY, '-S', '127.0.0.1:'.$port, base_path('vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php')],
        public_path(),
        [
            'APP_DEBUG' => 'false',
            'DB_CONNECTION' => 'sqlite',
            'DB_DATABASE' => $dbPath,
            'DB_BUSY_TIMEOUT' => '15000',
            'CACHE_STORE' => 'array',
            'SESSION_DRIVER' => 'array',
            'MAIL_MAILER' => 'array',
            'QUEUE_CONNECTION' => 'sync',
            'SLOTWISE_RATE_LIMIT_BOOK' => '1000', // exercise the algorithm, not the throttle
            'PHP_CLI_SERVER_WORKERS' => '8',
        ],
    );

    $server->setTimeout(120)->start();

    return $server;
}

function waitUntilServing(Process $server, int $port, int $maxMs = 20000): bool
{
    $deadline = microtime(true) + $maxMs / 1000;

    while (microtime(true) < $deadline) {
        if (! $server->isRunning()) {
            return false;
        }

        // Body check, not just status: a misconfigured docroot still answers
        // with a 200 that carries a PHP fatal error page.
        $probe = new Process(['curl', '-s', '-m', '3', 'http://127.0.0.1:'.$port.'/up']);
        $probe->run();

        if ($probe->isSuccessful() && str_contains($probe->getOutput(), 'Application up')) {
            return true;
        }

        usleep(200_000);
    }

    return false;
}

function fireBookingRequests(string $url, string $payload, int $count): array
{
    $requests = [];

    for ($i = 0; $i < $count; $i++) {
        $requests[] = new Process([
            'curl', '-s', '-m', '30', '-w', "\n%{http_code}",
            '-H', 'Content-Type: application/json',
            '-H', 'Accept: application/json',
            '-d', $payload,
            $url,
        ]);
    }

    // All 20 fire before any of them is waited on — real concurrency, not a loop.
    foreach ($requests as $request) {
        $request->setTimeout(60)->start();
    }

    $responses = [];

    foreach ($requests as $request) {
        $request->wait();

        $output = explode("\n", trim($request->getOutput()));
        $responses[] = [(int) end($output), implode("\n", array_slice($output, 0, -1))];
    }

    return $responses;
}

test('20 parallel attempts on the same slot produce exactly one booking', function (): void {
    $port = random_int(23000, 42000);
    $this->server = startRaceServer($this->dbPath, $port);

    if (! waitUntilServing($this->server, $port)) {
        $this->fail('The test HTTP server failed to start: '.$this->server->getErrorOutput());
    }

    $responses = fireBookingRequests(
        "http://127.0.0.1:{$port}/race-salon/book",
        json_encode([
            'service_id' => $this->service->id,
            'staff_id' => $this->staff->id,
            'starts_at' => bookingDay()->format('Y-m-d').' 10:00',
            'client' => ['name' => 'Racer', 'email' => 'racer@example.test', 'phone' => null],
        ]),
        20,
    );

    $created = array_filter($responses, fn (array $r): bool => $r[0] === 201);
    $conflicts = array_filter($responses, fn (array $r): bool => $r[0] === 422);
    $serverErrors = array_filter($responses, fn (array $r): bool => $r[0] >= 500);

    expect(count($created))->toBe(1)
        ->and(count($serverErrors))->toBe(0)
        ->and(count($created) + count($conflicts))->toBe(20);

    foreach ($conflicts as [$status, $body]) {
        expect($status)->toBe(422)
            ->and(json_decode($body, true)['code'])->toBe('SLOT_TAKEN')
            ->and(json_decode($body, true)['error'])->toBe('That slot was just taken — pick another.');
    }

    expect(Appointment::withoutTenantScope()->count())->toBe(1)
        ->and(Client::withoutTenantScope()->count())->toBe(1)
        ->and(Reminder::withoutTenantScope()->count())->toBe(1);

    // Exactly one booked audit row for the one winning booking.
    expect(Appointment::withoutTenantScope()->first()->id)
        ->toBe((int) json_decode(reset($created)[1], true)['appointment_id']);
});

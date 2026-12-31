<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Pest test configuration
|--------------------------------------------------------------------------
|
| Every Slotwise test runs inside the Laravel application with the database
| refreshed between tests (sqlite :memory: per phpunit.xml). The contracts
| keep the suite dialect-neutral, so both Feature and Unit suites boot the
| full app and migrate a fresh schema per test.
|
*/

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('Feature', 'Unit');

// Shared plain-function fixtures (booking suites): Pest does not include
// sibling test files when filtering, so helpers live outside the suites.
require_once __DIR__.'/Helpers/BookingTestHelpers.php';

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
|
| Reusable expectation used by the tenancy matrix and CRUD suites: a
| cross-tenant access must be indistinguishable from a missing resource.
|
*/

expect()->extend('toBeNotFoundEnvelope', function () {
    expect($this->value->status())->toBe(404)
        ->and($this->value->json('code'))->toBe('NOT_FOUND');

    return $this;
});

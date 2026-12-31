<?php

/**
 * contracts/api.md error envelope for JSON endpoints.
 */
test('a JSON 404 carries the NOT_FOUND envelope', function (): void {
    $response = $this->getJson('/definitely-not-a-route');

    expect($response)->toBeNotFoundEnvelope();
});

test('an unauthenticated JSON app request carries UNAUTHENTICATED', function (): void {
    $response = $this->getJson('/dashboard');

    expect($response->status())->toBe(401)
        ->and($response->json('code'))->toBe('UNAUTHENTICATED')
        ->and($response->json('error'))->toBeString()->not->toBeEmpty();
});

test('unauthenticated page requests redirect to the login page', function (): void {
    $this->get('/dashboard')->assertRedirect(route('login'));
});

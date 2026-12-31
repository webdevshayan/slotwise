<?php

test('the application home page renders', function (): void {
    $response = $this->get('/');

    $response->assertOk();
    $response->assertViewIs('welcome');
});

test('the framework health endpoint responds ok', function (): void {
    $this->get('/up')->assertOk();
});

<?php

use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Auth\RegisterController;
use App\Http\Controllers\DashboardController;
use Illuminate\Support\Facades\Route;

Route::get('/', static fn () => view('welcome'));

/*
|--------------------------------------------------------------------------
| Auth routes (contracts/api.md) — 10/min/IP on every auth route
|--------------------------------------------------------------------------
*/

Route::middleware(['guest', 'throttle:auth'])->group(static function (): void {
    Route::get('/register', [RegisterController::class, 'create'])->name('register');
    Route::post('/register', [RegisterController::class, 'store'])->name('register.store');
    Route::get('/login', [LoginController::class, 'create'])->name('login');
    Route::post('/login', [LoginController::class, 'store'])->name('login.store');
});

Route::post('/logout', [LoginController::class, 'destroy'])
    ->middleware('auth')
    ->name('logout');

/*
|--------------------------------------------------------------------------
| App routes (session auth) — auth → SetTenantContext per contracts/tenancy.md
|--------------------------------------------------------------------------
*/

Route::middleware(['auth', 'tenant.context'])->group(static function (): void {
    Route::get('/dashboard', DashboardController::class)->name('dashboard');
});

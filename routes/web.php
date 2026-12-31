<?php

use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Auth\RegisterController;
use App\Http\Controllers\AvailabilityController;
use App\Http\Controllers\AvailabilityExceptionController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\ServiceController;
use App\Http\Controllers\StaffController;
use Illuminate\Support\Facades\Route;

Route::get('/', static fn () => view('welcome'));

/*
|--------------------------------------------------------------------------
| Auth routes (contracts/api.md) — 10/min/IP on every auth route
|--------------------------------------------------------------------------
*/

// Throttle runs before guest so every attempt counts against the IP limit
// (contracts/api.md: 10/min/IP on all auth routes).
Route::middleware(['throttle:auth', 'guest'])->group(static function (): void {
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

    /*
     * Owner-only management surfaces (contracts/api.md): services + staff.
     * Same-tenant role violations 403 ROLE_FORBIDDEN; cross-tenant ids 404
     * via the tenant scope.
     */
    Route::middleware('role.owner')->group(static function (): void {
        Route::get('/services', [ServiceController::class, 'index'])->name('services.index');
        Route::post('/services', [ServiceController::class, 'store'])->name('services.store');
        Route::get('/services/{service}', [ServiceController::class, 'show'])->name('services.show');
        Route::put('/services/{service}', [ServiceController::class, 'update'])->name('services.update');
        Route::delete('/services/{service}', [ServiceController::class, 'destroy'])->name('services.destroy');

        Route::get('/staff', [StaffController::class, 'index'])->name('staff.index');
        Route::post('/staff', [StaffController::class, 'store'])->name('staff.store');
        Route::get('/staff/{staff}', [StaffController::class, 'show'])->name('staff.show');
        Route::put('/staff/{staff}', [StaffController::class, 'update'])->name('staff.update');
        Route::delete('/staff/{staff}', [StaffController::class, 'destroy'])->name('staff.destroy');

        // Availability rules + exceptions (M3, contracts/api.md owner routes).
        Route::get('/staff/{staff}/availability', [AvailabilityController::class, 'show'])->name('staff.availability.show');
        Route::put('/staff/{staff}/availability', [AvailabilityController::class, 'update'])->name('staff.availability.update');
        Route::post('/staff/{staff}/exceptions', [AvailabilityExceptionController::class, 'store'])->name('staff.exceptions.store');
        Route::delete('/staff/{staff}/exceptions/{exception}', [AvailabilityExceptionController::class, 'destroy'])->name('staff.exceptions.destroy');
    });
});

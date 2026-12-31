<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

final class LoginController extends Controller
{
    public function create(): Response
    {
        return Inertia::render('Auth/Login');
    }

    public function store(LoginRequest $request): RedirectResponse
    {
        $attempt = Auth::attempt([
            'email' => $request->loginEmail(),
            'password' => $request->loginPassword(),
        ]);

        if (! $attempt) {
            throw ValidationException::withMessages([
                'email' => 'These credentials do not match our records.',
            ]);
        }

        // Session fixation defense: the id rotates on every login (api.md).
        $request->session()->regenerate();

        return redirect()->intended(route('dashboard'));
    }

    public function destroy(Request $request): RedirectResponse
    {
        Auth::logout();

        // Rotate the session id again on logout (api.md), then a fresh CSRF token.
        $request->session()->invalidate();
        $request->session()->regenerate();

        $request->session()->regenerateToken();

        return redirect('/');
    }
}

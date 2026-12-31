<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\RegisterRequest;
use App\Services\Onboarding\OnboardingService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Inertia\Response;

final class RegisterController extends Controller
{
    public function __construct(private readonly OnboardingService $onboarding) {}

    public function create(): Response
    {
        return Inertia::render('Auth/Register');
    }

    /**
     * One atomic step: tenant + owner + trial + demo seed (contracts/api.md).
     */
    public function store(RegisterRequest $request): RedirectResponse
    {
        $provisioned = $this->onboarding->provision(
            $request->tenantName(),
            $request->requestedSlug(),
            $request->ownerName(),
            $request->ownerEmail(),
            $request->password(),
        );

        Auth::login($provisioned->owner);
        $request->session()->regenerate();

        return redirect()->intended(route('dashboard'));
    }
}

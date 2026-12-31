<?php

namespace App\Services\Onboarding;

use App\Models\Tenant;
use App\Models\User;

/** Result of the atomic onboarding transaction: the new tenant + its owner. */
final class ProvisionedTenant
{
    public function __construct(
        public readonly Tenant $tenant,
        public readonly User $owner,
    ) {}
}

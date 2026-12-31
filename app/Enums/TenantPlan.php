<?php

namespace App\Enums;

enum TenantPlan: string
{
    case None = 'none';
    case Starter = 'starter';
    case Pro = 'pro';
}

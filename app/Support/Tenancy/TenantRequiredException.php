<?php

namespace App\Support\Tenancy;

use RuntimeException;

/**
 * Thrown when a tenant-owned row is created without `tenant_id`, or a
 * tenant-scoped query runs without tenant context. In production this is a
 * bug (500), never a data leak; in tests it is missing setup.
 */
final class TenantRequiredException extends RuntimeException {}

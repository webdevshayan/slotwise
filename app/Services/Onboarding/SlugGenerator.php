<?php

namespace App\Services\Onboarding;

use App\Models\Tenant;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Builds a tenant slug that satisfies the contract regex
 * ^[a-z0-9-]{3,40}$, avoids the reserved-word list (config), and is unique
 * in `tenants.slug`. Uniqueness is check-then-use; the DB unique constraint
 * remains the authority and races surface as a validation error upstream.
 */
final class SlugGenerator
{
    /** @throws \InvalidArgumentException when an explicitly requested slug is unusable */
    public function generate(string $tenantName, ?string $requestedSlug): string
    {
        $explicit = $requestedSlug !== null && $requestedSlug !== '';
        $base = Str::slug($explicit ? (string) $requestedSlug : $tenantName);

        if ($this->isReserved($base)) {
            if ($explicit) {
                throw new \InvalidArgumentException('That workspace address is reserved.');
            }

            $base .= '-app';
        }

        if (preg_match(config()->string('slotwise.slug_regex'), $base) !== 1) {
            throw new \InvalidArgumentException(
                $explicit
                    ? 'Workspace addresses use lowercase letters, numbers and dashes (3-40 characters).'
                    : 'Could not derive a valid slug from the business name; provide one explicitly.'
            );
        }

        return $this->firstFree($base);
    }

    private function firstFree(string $base): string
    {
        $attempts = config()->integer('slotwise.slug_max_attempts');
        $candidate = $base;

        for ($attempt = 0; $attempt < $attempts; $attempt++) {
            if (! Tenant::query()->where('slug', $candidate)->exists()) {
                return $candidate;
            }

            $candidate = $base.'-'.($attempt + 2);
        }

        throw new RuntimeException('Could not derive a free tenant slug.');
    }

    private function isReserved(string $slug): bool
    {
        return in_array($slug, config()->array('slotwise.reserved_slugs'), true);
    }
}

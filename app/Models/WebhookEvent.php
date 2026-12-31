<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Provider webhook idempotency ledger (contracts/data.md). `event_id` is
 * provider-global and UNIQUE — the documented exception to the "every
 * uniqueness includes tenant_id" rule, because events arrive before the
 * customer → tenant mapping is resolved. Deliberately NOT tenant-scoped
 * (no BelongsToTenant — see the reflection gate exclusions).
 *
 * @property int $id
 * @property string $provider
 * @property string $event_id
 * @property string $payload
 * @property Carbon|null $processed_at
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
final class WebhookEvent extends Model
{
    protected $fillable = [
        'provider',
        'event_id',
        'payload',
        'processed_at',
    ];

    protected function casts(): array
    {
        return [
            'processed_at' => 'datetime',
        ];
    }

    /**
     * @return array<array-key, mixed>|null the decoded Stripe event payload
     */
    public function eventPayload(): ?array
    {
        $decoded = json_decode($this->payload, true);

        return is_array($decoded) ? $decoded : null;
    }
}

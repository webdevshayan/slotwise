<?php

namespace App\Models;

use App\Enums\ReminderChannel;
use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Reminder queue row; the dispatcher sends rows where scheduled_for <= now
 * AND sent_at IS NULL and never sends a row twice (contracts/booking.md).
 *
 * @property int $id
 * @property int $tenant_id
 * @property int $appointment_id
 * @property ReminderChannel $channel
 * @property Carbon $scheduled_for
 * @property Carbon|null $sent_at
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class Reminder extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'appointment_id',
        'channel',
        'scheduled_for',
        'sent_at',
    ];

    protected function casts(): array
    {
        return [
            'appointment_id' => 'integer',
            'channel' => ReminderChannel::class,
            'scheduled_for' => 'datetime',
            'sent_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Tenant, $this>
     */
    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    /**
     * @return BelongsTo<Appointment, $this>
     */
    public function appointment(): BelongsTo
    {
        return $this->belongsTo(Appointment::class);
    }
}

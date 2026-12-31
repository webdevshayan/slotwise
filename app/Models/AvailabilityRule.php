<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToTenant;
use Database\Factories\AvailabilityRuleFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Weekly availability template: one window per weekday per staff. Times are
 * TIME columns (HH:MM:SS) interpreted in the tenant timezone.
 *
 * @property int $id
 * @property int $tenant_id
 * @property int $staff_id
 * @property int $weekday
 * @property string $start_time
 * @property string $end_time
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class AvailabilityRule extends Model
{
    /** @use HasFactory<AvailabilityRuleFactory> */
    use BelongsToTenant, HasFactory;

    protected $fillable = [
        'staff_id',
        'weekday',
        'start_time',
        'end_time',
    ];

    protected function casts(): array
    {
        return [
            'staff_id' => 'integer',
            'weekday' => 'integer',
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
     * @return BelongsTo<Staff, $this>
     */
    public function staff(): BelongsTo
    {
        return $this->belongsTo(Staff::class);
    }
}

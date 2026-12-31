<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToTenant;
use Database\Factories\AvailabilityExceptionFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Per-date availability override. `is_off` (day off) takes precedence over
 * `custom_window`, which replaces the weekly template; breaks are the gaps
 * between custom windows (contracts/data.md).
 *
 * @property int $id
 * @property int $tenant_id
 * @property int $staff_id
 * @property Carbon $date
 * @property bool $is_off
 * @property array<int, array{start: string, end: string}>|null $custom_window
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class AvailabilityException extends Model
{
    /** @use HasFactory<AvailabilityExceptionFactory> */
    use BelongsToTenant, HasFactory;

    protected $fillable = [
        'staff_id',
        'date',
        'is_off',
        'custom_window',
    ];

    protected function casts(): array
    {
        return [
            'staff_id' => 'integer',
            'date' => 'date:Y-m-d',
            'is_off' => 'boolean',
            'custom_window' => 'array',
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

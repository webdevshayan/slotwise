<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Append-only audit trail (contracts/booking.md entry contract). No update
 * or delete path may ever exist for this model — CI blocks such calls and
 * there are no mutators here.
 *
 * @property int $id
 * @property int $tenant_id
 * @property int|null $user_id
 * @property string $action
 * @property string $subject_type
 * @property int $subject_id
 * @property array<string, mixed> $diff_json
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class AuditLog extends Model
{
    use BelongsToTenant;

    /**
     * The audit table is intentionally singular (contracts/data.md schema:
     * `audit_log`, append-only).
     */
    protected $table = 'audit_log';

    protected $fillable = [
        'user_id',
        'action',
        'subject_type',
        'subject_id',
        'diff_json',
    ];

    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'subject_id' => 'integer',
            'diff_json' => 'array',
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
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}

<?php

namespace App\Models;

use App\Enums\TenantPlan;
use App\Enums\UserRole;
use Database\Factories\TenantFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Laravel\Cashier\Billable;

/**
 * @property int $id
 * @property string $name
 * @property string $slug
 * @property TenantPlan $plan
 * @property string|null $stripe_id
 * @property Carbon|null $trial_ends_at
 * @property Carbon|null $payment_failed_at
 * @property string $timezone
 * @property string $currency
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class Tenant extends Model
{
    /**
     * M9 (contracts/billing.md): the Tenant — not the User — is the Stripe
     * billable. `tenants.stripe_id` and `tenants.trial_ends_at` are the
     * columns Cashier reads/writes; Cashier subscription rows sync only
     * from the webhook path. Never used for gating: `tenants.plan` is the
     * denormalized gating source of truth.
     */
    use Billable;

    /** @use HasFactory<TenantFactory> */
    use HasFactory;

    protected $fillable = [
        'name',
        'slug',
        'plan',
        'stripe_id',
        'trial_ends_at',
        'timezone',
        'currency',
    ];

    protected function casts(): array
    {
        return [
            'plan' => TenantPlan::class,
            'trial_ends_at' => 'datetime',
            'payment_failed_at' => 'datetime',
        ];
    }

    /**
     * @return HasMany<User, $this>
     */
    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    /**
     * @return HasMany<User, $this>
     */
    public function owners(): HasMany
    {
        return $this->users()->where('role', UserRole::Owner->value);
    }

    /**
     * @return HasMany<Service, $this>
     */
    public function services(): HasMany
    {
        return $this->hasMany(Service::class);
    }

    /**
     * @return HasMany<Staff, $this>
     */
    public function staff(): HasMany
    {
        return $this->hasMany(Staff::class);
    }

    /**
     * @return HasMany<Client, $this>
     */
    public function clients(): HasMany
    {
        return $this->hasMany(Client::class);
    }

    /**
     * @return HasMany<Appointment, $this>
     */
    public function appointments(): HasMany
    {
        return $this->hasMany(Appointment::class);
    }
}

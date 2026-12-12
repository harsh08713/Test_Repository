<?php

namespace App\Modules\Portal\Models;

use App\Models\User;
use App\Modules\Masters\Models\Ledger;
use App\Modules\Portal\Policies\PortalUserPolicy;
use App\Modules\Shared\Models\Company;
use App\Modules\Shared\Models\Location;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * One of a customer's people, signed in to the customer portal. **Not a staff user**: no roles, no permissions, no branches — it reaches only the records
 * of its own customer ledger in its own company, and only through `PortalAccess`. It has no tenant scope on purpose (the `portal` guard must find it
 * before any company is known), so a staff screen always narrows it with `forCompany()`. Written only by `PortalAccountService`; never deleted.
 *
 * @property int $id
 * @property int $company_id
 * @property int $customer_ledger_id
 * @property int $location_id
 * @property string $name
 * @property string $email
 * @property string|null $mobile
 * @property string|null $password
 * @property string $state invited|active|revoked
 * @property string|null $token_hash
 * @property string|null $token_purpose invite|reset
 * @property Carbon|null $token_expires_at
 * @property Carbon|null $invited_at
 * @property int|null $invited_by
 * @property Carbon|null $activated_at
 * @property Carbon|null $last_login_at
 * @property Carbon|null $revoked_at
 * @property int|null $revoked_by
 * @property string|null $revoke_reason
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read Ledger|null $customer
 * @property-read Location|null $location
 */
#[UsePolicy(PortalUserPolicy::class)]
class PortalUser extends Authenticatable
{
    use Notifiable;

    public const STATES = ['invited' => 'Invited', 'active' => 'Active', 'revoked' => 'Access revoked'];

    protected $table = 'portal_users';

    /** Nothing is mass-assigned: the service sets every column with forceFill. */
    protected $guarded = ['*'];

    protected $hidden = ['password', 'remember_token', 'token_hash'];

    protected $attributes = ['state' => 'invited'];

    protected static function booted(): void
    {
        static::deleting(fn () => throw new LogicException('A portal account is never deleted: revoke its access instead.'));
    }

    protected function casts(): array
    {
        return [
            'password' => 'hashed',
            'token_expires_at' => 'datetime',
            'invited_at' => 'datetime',
            'activated_at' => 'datetime',
            'last_login_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeForCompany(Builder $query, int $companyId): Builder
    {
        return $query->where('portal_users.company_id', $companyId);
    }

    public function isActive(): bool
    {
        return $this->state === 'active';
    }

    /** @return BelongsTo<Ledger, $this> */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Ledger::class, 'customer_ledger_id');
    }

    /** @return BelongsTo<Location, $this> */
    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    /** @return BelongsTo<Company, $this> */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /** @return BelongsTo<User, $this> */
    public function inviter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'invited_by');
    }

    /** @return BelongsTo<User, $this> */
    public function revoker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'revoked_by');
    }

    /** @return HasMany<PortalEvent, $this> */
    public function events(): HasMany
    {
        return $this->hasMany(PortalEvent::class);
    }
}

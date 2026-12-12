<?php

namespace App\Modules\Support\Models;

use App\Models\User;
use App\Modules\Portal\Models\PortalUser;
use App\Modules\Shared\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * One move of a ticket: a change of state (`state`) or of owner (`owner`), who made it and why. Append-only evidence.
 *
 * @property int $id
 * @property int $company_id
 * @property int $ticket_id
 * @property string $event state|owner
 * @property string|null $from_value
 * @property string|null $to_value
 * @property string|null $note
 * @property int|null $user_id
 * @property int|null $portal_user_id
 * @property Carbon $created_at
 */
class TicketHistory extends Model
{
    use BelongsToCompany;

    public const UPDATED_AT = null;

    protected $table = 'ticket_history';

    protected $guarded = ['id', 'company_id'];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('A ticket’s history is never changed.'));
        static::deleting(fn () => throw new LogicException('A ticket’s history is never deleted.'));
    }

    /** @return BelongsTo<User, $this> */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * The customer's person, when the customer did it through the portal (then `user_id` is null).
     *
     * @return BelongsTo<PortalUser, $this>
     */
    public function portalUser(): BelongsTo
    {
        return $this->belongsTo(PortalUser::class, 'portal_user_id');
    }

    /** Who did it. A set id always has its row: portal accounts are never deleted, and a deleted user's id is set to null. */
    public function byWhom(): string
    {
        if ($this->portal_user_id !== null) {
            return $this->portalUser->name.' (customer, through the portal)';
        }

        return $this->user_id === null ? 'a former user' : $this->actor->name;
    }
}

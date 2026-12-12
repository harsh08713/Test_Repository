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
 * Something said on a ticket: a reply meant for the customer (`customer`) or an internal note the customer never sees (`internal`). Append-only.
 *
 * @property int $id
 * @property int $company_id
 * @property int $ticket_id
 * @property int|null $user_id
 * @property int|null $portal_user_id the customer's person who wrote it through the portal
 * @property string $visibility customer|internal
 * @property string $body
 * @property Carbon $created_at
 */
class TicketNote extends Model
{
    use BelongsToCompany;

    public const UPDATED_AT = null;

    public const VISIBILITY = ['customer' => 'Reply to the customer', 'internal' => 'Internal note'];

    protected $guarded = ['id', 'company_id'];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('What was said on a ticket is never changed.'));
        static::deleting(fn () => throw new LogicException('What was said on a ticket is never deleted.'));
    }

    /** @return BelongsTo<User, $this> */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * The customer's person, when the customer wrote it through the portal (then `user_id` is null and the note is visible to the customer).
     *
     * @return BelongsTo<PortalUser, $this>
     */
    public function portalUser(): BelongsTo
    {
        return $this->belongsTo(PortalUser::class, 'portal_user_id');
    }

    public function fromCustomer(): bool
    {
        return $this->portal_user_id !== null;
    }
}

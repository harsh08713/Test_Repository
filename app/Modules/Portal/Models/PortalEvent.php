<?php

namespace App\Modules\Portal\Models;

use App\Models\User;
use App\Modules\Shared\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * Something that happened to or through a portal account — invited, signed in, a quotation answered, a ticket raised, a file downloaded, access revoked.
 * Evidence: append-only, written only by `PortalLog`.
 *
 * @property int $id
 * @property int $company_id
 * @property int $portal_user_id
 * @property string $event
 * @property string|null $subject_type
 * @property int|null $subject_id
 * @property string|null $detail
 * @property int|null $staff_id
 * @property string|null $ip
 * @property Carbon $created_at
 */
class PortalEvent extends Model
{
    use BelongsToCompany;

    public const UPDATED_AT = null;

    public const EVENTS = [
        'invited' => 'Invited', 'invitation_resent' => 'Invitation sent again', 'invitation_failed' => 'Invitation e-mail failed', 'activated' => 'Accepted the invitation',
        'signed_in' => 'Signed in', 'sign_in_refused' => 'Sign-in refused', 'signed_out' => 'Signed out',
        'reset_requested' => 'Asked for a new password', 'password_reset' => 'Set a new password', 'password_changed' => 'Changed the password',
        'quotation_accepted' => 'Accepted a quotation', 'quotation_declined' => 'Declined a quotation',
        'ticket_raised' => 'Raised a ticket', 'ticket_reply' => 'Wrote on a ticket', 'preference_changed' => 'Changed a contact preference',
        'downloaded' => 'Downloaded a document', 'revoked' => 'Access revoked', 'reopened' => 'Access opened again',
    ];

    protected $table = 'portal_events';

    protected $guarded = ['*'];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('A portal event is never changed.'));
        static::deleting(fn () => throw new LogicException('A portal event is never deleted.'));
    }

    protected function casts(): array
    {
        return ['created_at' => 'datetime'];
    }

    /** @return BelongsTo<PortalUser, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(PortalUser::class, 'portal_user_id');
    }

    /** @return BelongsTo<User, $this> */
    public function staff(): BelongsTo
    {
        return $this->belongsTo(User::class, 'staff_id');
    }

    public function label(): string
    {
        return self::EVENTS[$this->event] ?? $this->event;
    }
}

<?php

namespace App\Modules\Calls\Models;

use App\Models\User;
use App\Modules\Shared\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * A review of one connected call against the company's checklist, by someone other than the person who was on the call. Made once and never changed
 * (CallService::review); its score is worked out from its lines, never typed.
 *
 * @property int $id
 * @property int $company_id
 * @property int $phone_call_id
 * @property int $reviewer_id
 * @property string|null $score
 * @property string|null $comments
 * @property Carbon $created_at
 */
class CallReview extends Model
{
    use BelongsToCompany;

    public const UPDATED_AT = null;

    public const RATINGS = ['yes' => 'Done', 'partly' => 'Partly', 'no' => 'Not done', 'na' => 'Does not apply'];

    protected $guarded = ['id', 'company_id'];

    protected function casts(): array
    {
        return ['score' => 'decimal:2', 'created_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('A call review is never changed.'));
        static::deleting(fn () => throw new LogicException('A call review is never deleted.'));
    }

    /** @return BelongsTo<PhoneCall, $this> */
    public function call(): BelongsTo
    {
        return $this->belongsTo(PhoneCall::class, 'phone_call_id');
    }

    /** @return BelongsTo<User, $this> */
    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewer_id');
    }

    /** @return HasMany<CallReviewLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(CallReviewLine::class)->orderBy('line_no');
    }
}

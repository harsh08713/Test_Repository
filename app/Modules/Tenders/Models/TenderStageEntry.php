<?php

namespace App\Modules\Tenders\Models;

use App\Models\User;
use App\Modules\Shared\Models\Concerns\BelongsToCompany;
use App\Modules\Tenders\Enums\TenderStage;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * One move of a tender from one stage to another, who made it and why. Append-only evidence written by TenderService: never edited or deleted.
 *
 * @property int $tender_id
 * @property TenderStage|null $from_stage
 * @property TenderStage $to_stage
 * @property string|null $note
 * @property int|null $user_id
 * @property Carbon $created_at
 */
class TenderStageEntry extends Model
{
    use BelongsToCompany;

    public const UPDATED_AT = null;

    protected $table = 'tender_stage_history';

    protected $guarded = ['id', 'company_id'];

    protected function casts(): array
    {
        return ['from_stage' => TenderStage::class, 'to_stage' => TenderStage::class, 'created_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('A tender’s stage history is a record and cannot be changed.'));
        static::deleting(fn () => throw new LogicException('A tender’s stage history is a record and cannot be deleted.'));
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}

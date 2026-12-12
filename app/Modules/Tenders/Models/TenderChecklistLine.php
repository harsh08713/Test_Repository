<?php

namespace App\Modules\Tenders\Models;

use App\Models\User;
use App\Modules\Shared\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * A paper the bid needs (a manufacturer's authorisation, a turnover certificate…), ticked when it is ready. Copied from the standard list when the tender is
 * made; more can be added. Written only by TenderService; a line is never deleted (an unneeded one is marked not required). Once the tender is decided the
 * list stands as it was.
 *
 * @property int $tender_id
 * @property int $position
 * @property string $name
 * @property bool $required
 * @property Carbon|null $done_at
 * @property int|null $done_by
 * @property string|null $note
 */
class TenderChecklistLine extends Model
{
    use BelongsToCompany;

    protected $table = 'tender_checklist';

    protected $guarded = ['id', 'company_id'];

    protected function casts(): array
    {
        return ['position' => 'integer', 'required' => 'boolean', 'done_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::deleting(fn () => throw new LogicException('A line of a tender’s checklist is not deleted: mark it as not required instead.'));
    }

    /** @return BelongsTo<Tender, $this> */
    public function tender(): BelongsTo
    {
        return $this->belongsTo(Tender::class);
    }

    /** @return BelongsTo<User, $this> */
    public function doer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'done_by');
    }

    public function isDone(): bool
    {
        return $this->done_at !== null;
    }
}

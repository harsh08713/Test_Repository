<?php

namespace App\Modules\JobWork\Models;

use App\Modules\Inventory\Models\Batch;
use App\Modules\Shared\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * What one entry did to one input line: material **sent**, **returned** unused, or **wasted** (lost at the job worker and written off), with the value it carried. Append-only.
 *
 * @property int $id
 * @property int $company_id
 * @property int $job_work_entry_id
 * @property int $job_work_line_id
 * @property int $item_id
 * @property int|null $batch_id
 * @property string $movement sent|returned|wasted
 * @property string $quantity
 * @property string $value
 */
class JobWorkEntryLine extends Model
{
    use BelongsToCompany;

    protected $guarded = ['id', 'company_id'];

    protected function casts(): array
    {
        return ['quantity' => 'decimal:3', 'value' => 'decimal:2'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('This entry is a record and cannot be changed.'));
        static::deleting(fn () => throw new LogicException('This entry is a record and cannot be deleted.'));
    }

    /** @return BelongsTo<JobWorkEntry, $this> */
    public function entry(): BelongsTo
    {
        return $this->belongsTo(JobWorkEntry::class, 'job_work_entry_id');
    }

    /** @return BelongsTo<JobWorkLine, $this> */
    public function line(): BelongsTo
    {
        return $this->belongsTo(JobWorkLine::class, 'job_work_line_id');
    }

    /** @return BelongsTo<Batch, $this> */
    public function batch(): BelongsTo
    {
        return $this->belongsTo(Batch::class);
    }
}

<?php

namespace App\Modules\JobWork\Models;

use App\Models\User;
use App\Modules\Inventory\Models\Batch;
use App\Modules\Shared\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * A dispatch (material sent on a delivery challan) or a receipt (processed units back, rejects, material returned or lost). **Append-only evidence**, written by `JobWorkService`:
 * never edited or deleted — a mistake is put right by a stock correction and a note.
 *
 * @property int $id
 * @property int $company_id
 * @property int $job_work_order_id
 * @property string $kind dispatch|receipt
 * @property string|null $challan_no
 * @property string|null $document_no
 * @property string $good_quantity
 * @property string $rejected_quantity
 * @property string|null $reject_reason
 * @property int|null $batch_id
 * @property string $unit_cost
 * @property string $charge_amount
 * @property string $entry_key
 * @property int|null $recorded_by
 * @property Carbon $recorded_at
 */
class JobWorkEntry extends Model
{
    use BelongsToCompany;

    protected $guarded = ['id', 'company_id'];

    protected function casts(): array
    {
        return ['good_quantity' => 'decimal:3', 'rejected_quantity' => 'decimal:3', 'unit_cost' => 'decimal:4', 'charge_amount' => 'decimal:2', 'recorded_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('This entry is a record and cannot be changed.'));
        static::deleting(fn () => throw new LogicException('This entry is a record and cannot be deleted.'));
    }

    /** @return BelongsTo<JobWorkOrder, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(JobWorkOrder::class, 'job_work_order_id');
    }

    /** @return HasMany<JobWorkEntryLine, $this> */
    public function movements(): HasMany
    {
        return $this->hasMany(JobWorkEntryLine::class)->orderBy('id');
    }

    /** @return BelongsTo<Batch, $this> */
    public function batch(): BelongsTo
    {
        return $this->belongsTo(Batch::class);
    }

    /** @return BelongsTo<User, $this> */
    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }
}

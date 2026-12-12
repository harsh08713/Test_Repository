<?php

namespace App\Modules\JobWork\Models;

use App\Modules\JobWork\Policies\JobWorkOrderPolicy;
use App\Modules\Masters\Models\Item;
use App\Modules\Masters\Models\Ledger;
use App\Modules\Shared\Models\Concerns\BelongsToLocation;
use App\Modules\Shared\Models\Concerns\ValidatesParentCompany;
use App\Modules\Shared\Models\TenantModel;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * Send material to a job worker for a process and receive the processed item back. Its `state` says where it stands; what was sent, received, returned and is still with the job worker is
 * **worked out** from the entries (`JobWorkFigures`), never stored on the order. Changed only through `JobWorkService`.
 *
 * @property string $order_number
 * @property int $location_id
 * @property Carbon $order_date
 * @property Carbon $expected_date
 * @property int $supplier_ledger_id
 * @property string $supplier_name
 * @property string $process
 * @property int $output_item_id
 * @property string $output_item_name
 * @property string $expected_quantity
 * @property string $rate
 * @property string $state draft|sent|completed|cancelled
 * @property Carbon|null $sent_at
 * @property Carbon|null $completed_at
 * @property string|null $completion_note
 * @property Carbon|null $cancelled_at
 * @property string|null $cancel_reason
 */
#[UsePolicy(JobWorkOrderPolicy::class)]
class JobWorkOrder extends TenantModel
{
    use BelongsToLocation, ValidatesParentCompany;

    public const STATES = ['draft' => 'Draft', 'sent' => 'With the job worker', 'completed' => 'Completed', 'cancelled' => 'Cancelled'];

    protected $attributes = ['state' => 'draft'];

    protected static function booted(): void
    {
        static::updating(function (self $order) {
            if (in_array((string) $order->getRawOriginal('state'), ['completed', 'cancelled'], true)) {
                throw new LogicException('A completed or cancelled job work order does not change.');
            }
        });

        static::deleting(fn () => throw new LogicException('A job work order is never deleted: cancel it instead.'));
    }

    protected function casts(): array
    {
        return [
            'order_date' => 'date:Y-m-d', 'expected_date' => 'date:Y-m-d', 'expected_quantity' => 'decimal:3', 'rate' => 'decimal:4',
            'sent_at' => 'datetime', 'completed_at' => 'datetime', 'cancelled_at' => 'datetime',
        ];
    }

    /** @return HasMany<JobWorkLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(JobWorkLine::class)->orderBy('line_no');
    }

    /** @return HasMany<JobWorkEntry, $this> */
    public function entries(): HasMany
    {
        return $this->hasMany(JobWorkEntry::class)->orderBy('id');
    }

    /** @return BelongsTo<Ledger, $this> */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Ledger::class, 'supplier_ledger_id');
    }

    /** @return BelongsTo<Item, $this> */
    public function outputItem(): BelongsTo
    {
        return $this->belongsTo(Item::class, 'output_item_id');
    }

    /** Material can be sent while the order is a draft or already with the job worker. */
    public function canSend(): bool
    {
        return in_array($this->state, ['draft', 'sent'], true);
    }

    public function isFinished(): bool
    {
        return in_array($this->state, ['completed', 'cancelled'], true);
    }

    /**
     * Orders with the job worker whose expected return date has passed — the date the order was planned for, not the GST limit (`job_work.return_days`,
     * which `JobWorkFigures` reports as overdue). The list's filter and the dashboards share it.
     *
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeLate(Builder $query, CarbonInterface $today): Builder
    {
        return $query->where($this->qualifyColumn('state'), 'sent')->where($this->qualifyColumn('expected_date'), '<', $today->toDateString());
    }

    protected function companyScopedParents(): array
    {
        return ['supplier_ledger_id' => Ledger::class, 'output_item_id' => Item::class];
    }
}

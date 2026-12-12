<?php

namespace App\Modules\Inventory\Models;

use App\Modules\Inventory\Policies\StockCountPolicy;
use App\Modules\Inventory\Services\StockCountFigures;
use App\Modules\Inventory\Services\StockCountService;
use App\Modules\Masters\Models\ItemGroup;
use App\Modules\Shared\Contracts\ApprovableDocument;
use App\Modules\Shared\Enums\DocumentType;
use App\Modules\Shared\Exceptions\ApprovalStateException;
use App\Modules\Shared\Models\Concerns\Approvable;
use App\Modules\Shared\Models\Concerns\BelongsToLocation;
use App\Modules\Shared\Models\Concerns\ValidatesParentCompany;
use App\Modules\Shared\Models\TenantModel;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * A stock count (physical inventory, or a cycle count of part of the stock) at one branch: a snapshot of the book stock, what people found, and — once
 * approved — the difference posted to the stock ledger exactly once (StockCountPoster). Data has one door, StockCountService. An approval document:
 * a pending or approved count never changes, and none is deleted.
 *
 * `stage` says where the counting is (counting → review); `state` is open or cancelled; `posted_at` says the difference is in the stock ledger.
 *
 * @property string $count_number
 * @property Carbon $count_date
 * @property int $location_id
 * @property string $scope all|group|cycle|chosen
 * @property int|null $item_group_id
 * @property int|null $cycle_days
 * @property bool $blind
 * @property string $stage counting|review
 * @property string $state open|cancelled
 * @property Carbon $snapshot_at
 * @property Carbon|null $counting_finished_at
 * @property Carbon|null $posted_at
 * @property Carbon|null $post_attempted_at
 * @property string|null $post_error
 * @property Carbon|null $cancelled_at
 * @property string|null $cancel_reason
 */
#[UsePolicy(StockCountPolicy::class)]
class StockCount extends TenantModel implements ApprovableDocument
{
    use Approvable, BelongsToLocation, ValidatesParentCompany;

    public const SCOPES = ['all' => 'All stock on hand', 'group' => 'One item group', 'cycle' => 'Cycle count (not counted lately)', 'chosen' => 'Chosen items (add them while counting)'];

    /** What may still change on a count that is waiting for approval or approved: the workflow and the posting. */
    private const MOVING_COLUMNS = ['approval_status', 'approved_by', 'approved_at', 'posted_at', 'post_attempted_at', 'post_error', 'updated_by', 'updated_at'];

    /** A count has no active/inactive `status`; it starts open and counting. */
    protected $attributes = ['state' => 'open', 'stage' => 'counting', 'blind' => true];

    protected static function booted(): void
    {
        static::updating(function (self $count) {
            $approval = (string) $count->getRawOriginal('approval_status');

            if (in_array($approval, ['pending', 'approved'], true) && array_diff(array_keys($count->getDirty()), self::MOVING_COLUMNS) !== []) {
                throw new LogicException('A stock count that is waiting for approval or approved cannot be changed.');
            }

            if ($count->getRawOriginal('state') === 'cancelled' && $count->isDirty()) {
                throw new LogicException('A cancelled stock count never changes.');
            }
        });

        static::deleting(fn () => throw new LogicException('A stock count is never deleted: cancel it instead.'));
    }

    protected function casts(): array
    {
        return [
            'count_date' => 'date:Y-m-d', 'blind' => 'boolean', 'snapshot_at' => 'datetime', 'counting_finished_at' => 'datetime',
            'posted_at' => 'datetime', 'post_attempted_at' => 'datetime', 'cancelled_at' => 'datetime',
        ];
    }

    public function isOpen(): bool
    {
        return $this->state === 'open';
    }

    public function isCancelled(): bool
    {
        return $this->state === 'cancelled';
    }

    /** May quantities still be recorded or lines be added? Open, not sent for approval (or sent back), and not posted. */
    public function isWorkable(): bool
    {
        return $this->isOpen() && $this->isEditableByWorkflow() && $this->posted_at === null;
    }

    /** Are the book figures hidden on the screen right now (a blind count, still counting)? */
    public function hidesBook(): bool
    {
        return $this->blind && $this->stage === 'counting' && $this->isOpen();
    }

    /** Where the count stands, as one word: counting, review, pending, unposted (approved, difference not posted yet), posted or cancelled. */
    public function standing(): string
    {
        return match (true) {
            $this->isCancelled() => 'cancelled',
            $this->posted_at !== null => 'posted',
            $this->isApproved() => 'unposted',
            $this->isPendingApproval() => 'pending',
            default => $this->stage,
        };
    }

    public function standingLabel(): string
    {
        return ['counting' => 'Counting', 'review' => 'Review', 'pending' => 'Waiting for approval', 'unposted' => 'Approved, not posted yet', 'posted' => 'Posted to stock', 'cancelled' => 'Cancelled'][$this->standing()] ?? $this->standing();
    }

    public function standingBadge(): string
    {
        return ['counting' => 'bg-sky-100 text-sky-800', 'review' => 'bg-violet-100 text-violet-800', 'pending' => 'bg-amber-100 text-amber-800', 'unposted' => 'bg-rose-100 text-rose-800',
            'posted' => 'bg-emerald-100 text-emerald-800', 'cancelled' => 'bg-slate-100 text-slate-600'][$this->standing()] ?? 'bg-slate-100 text-slate-700';
    }

    public function coverageLabel(): string
    {
        return self::SCOPES[$this->scope] ?? $this->scope;
    }

    public function approvalDocumentType(): DocumentType
    {
        return DocumentType::StockCount;
    }

    public function approvalUrl(): ?string
    {
        return route('inventory.counts.show', $this);
    }

    public function approvalTitle(): string
    {
        return "Stock count {$this->count_number}";
    }

    /** The value an approval level is graded by: every difference counted, shortages and excesses alike (FORMULAS.md `stock_count.gross_variance`). */
    public function approvalAmount(): ?string
    {
        return app(StockCountFigures::class)->summary($this)['gross_value'];
    }

    /** @throws ApprovalStateException */
    public function beforeSubmitForApproval(): void
    {
        if (($problem = app(StockCountService::class)->problemBeforeSubmit($this)) !== null) {
            throw ApprovalStateException::notReady($problem);
        }
    }

    /**
     * The approver signs off the lines as they stand: what was in the books, what was counted and at what cost.
     *
     * @return array<string, mixed>
     */
    protected function approvalFingerprintParts(): array
    {
        $parts = Arr::except($this->getAttributes(), ['id', 'approval_status', 'approved_by', 'approved_at', 'created_at', 'created_by', 'updated_at', 'updated_by', 'deleted_at',
            'posted_at', 'post_attempted_at', 'post_error']);

        $parts['lines'] = StockCountLine::query()->where('stock_count_id', $this->getKey())->orderBy('id')
            ->get(['id', 'item_id', 'batch_key', 'book_quantity', 'counted_quantity', 'unit_cost'])
            ->map(fn (StockCountLine $l) => [$l->id, $l->item_id, $l->batch_key, (string) $l->book_quantity, (string) $l->counted_quantity, (string) $l->unit_cost])->all();

        return $parts;
    }

    /** @return HasMany<StockCountLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(StockCountLine::class);
    }

    /** @return BelongsTo<ItemGroup, $this> */
    public function itemGroup(): BelongsTo
    {
        return $this->belongsTo(ItemGroup::class);
    }

    protected function companyScopedParents(): array
    {
        return ['item_group_id' => ItemGroup::class];
    }

    protected function auditLogName(): string
    {
        return 'stock_counts';
    }
}

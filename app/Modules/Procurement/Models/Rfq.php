<?php

namespace App\Modules\Procurement\Models;

use App\Models\User;
use App\Modules\Procurement\Policies\RfqPolicy;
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
 * A request for quotation: the same lines put to several suppliers of one branch. **Draft** (lines and suppliers can change) → **sent** (the lines are what the
 * suppliers were given and never change; quotations are recorded and more suppliers may be asked) → **awarded** (a supplier chosen per line and the purchase orders
 * made) or **cancelled**. Not an approval document: the purchase orders it makes are approved as usual. Never deleted. Written only through RfqService.
 *
 * @property string $rfq_number
 * @property Carbon $rfq_date
 * @property Carbon $reply_by
 * @property Carbon|null $needed_by
 * @property int $location_id
 * @property int|null $purchase_requisition_id
 * @property string $state draft|sent|awarded|cancelled
 * @property string|null $terms
 * @property Carbon|null $sent_at
 * @property int|null $sent_by
 * @property Carbon|null $awarded_at
 * @property int|null $awarded_by
 * @property Carbon|null $cancelled_at
 * @property string|null $cancel_reason
 */
#[UsePolicy(RfqPolicy::class)]
class Rfq extends TenantModel
{
    use BelongsToLocation, ValidatesParentCompany;

    public const STATES = ['draft' => 'Draft', 'sent' => 'Sent to suppliers', 'awarded' => 'Ordered', 'cancelled' => 'Cancelled'];

    public const MAX_SUPPLIERS = 10;

    /** No active/inactive `status`: the state says where it stands. */
    protected $attributes = ['state' => 'draft'];

    protected static function booted(): void
    {
        static::updating(function (self $rfq) {
            if (in_array((string) $rfq->getRawOriginal('state'), ['awarded', 'cancelled'], true)) {
                throw new LogicException('A request for quotation that has been ordered or cancelled does not change.');
            }

            $fixed = array_diff(array_keys($rfq->getDirty()), ['state', 'sent_at', 'sent_by', 'awarded_at', 'awarded_by', 'cancelled_at', 'cancel_reason', 'updated_by', 'updated_at']);

            if ((string) $rfq->getRawOriginal('state') === 'sent' && $fixed !== []) {
                throw new LogicException('A request for quotation that has been sent to suppliers does not change: cancel it and make a new one.');
            }
        });

        static::deleting(fn () => throw new LogicException('A request for quotation is never deleted: cancel it instead.'));
    }

    protected function casts(): array
    {
        return [
            'rfq_date' => 'date:Y-m-d', 'reply_by' => 'date:Y-m-d', 'needed_by' => 'date:Y-m-d',
            'sent_at' => 'datetime', 'awarded_at' => 'datetime', 'cancelled_at' => 'datetime',
        ];
    }

    /** @return HasMany<RfqItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(RfqItem::class)->orderBy('line_no');
    }

    /** @return HasMany<RfqSupplier, $this> */
    public function suppliers(): HasMany
    {
        return $this->hasMany(RfqSupplier::class)->orderBy('id');
    }

    /** @return BelongsTo<PurchaseRequisition, $this> */
    public function requisition(): BelongsTo
    {
        return $this->belongsTo(PurchaseRequisition::class, 'purchase_requisition_id');
    }

    /** @return BelongsTo<User, $this> */
    public function maker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function isDraft(): bool
    {
        return $this->state === 'draft';
    }

    public function isSent(): bool
    {
        return $this->state === 'sent';
    }

    public function isAwarded(): bool
    {
        return $this->state === 'awarded';
    }

    public function isCancelled(): bool
    {
        return $this->state === 'cancelled';
    }

    /** Still being worked on: a draft, or sent and waiting for quotations or a decision. */
    public function isOpen(): bool
    {
        return in_array($this->state, ['draft', 'sent'], true);
    }

    /**
     * Sent requests that are ready for a decision: at least one supplier has quoted, and either the reply-by date has passed or nobody is still to answer. The list's
     * "To decide" filter and the Today tile both use this, so the tile's number is the list's row count.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeToDecide(Builder $query, CarbonInterface $today): Builder
    {
        $supplier = fn (string $state) => fn ($q) => $q->from('rfq_suppliers as s')->whereColumn('s.rfq_id', 'rfqs.id')->whereNull('s.deleted_at')->where('s.state', $state);

        return $query->where('rfqs.state', 'sent')->whereExists($supplier('quoted'))
            ->where(fn (Builder $w) => $w->where('rfqs.reply_by', '<', $today->toDateString())->orWhereNotExists($supplier('invited')));
    }

    protected function companyScopedParents(): array
    {
        return ['purchase_requisition_id' => PurchaseRequisition::class];
    }
}

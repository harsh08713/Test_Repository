<?php

namespace App\Modules\InstalledBase\Models;

use App\Models\User;
use App\Modules\CRM\Models\Lead;
use App\Modules\InstalledBase\Policies\UpgradeOfferPolicy;
use App\Modules\InstalledBase\Services\UpgradeOfferService;
use App\Modules\Masters\Models\Ledger;
use App\Modules\Shared\Contracts\ApprovableDocument;
use App\Modules\Shared\Enums\DocumentType;
use App\Modules\Shared\Exceptions\ApprovalStateException;
use App\Modules\Shared\Models\Concerns\Approvable;
use App\Modules\Shared\Models\Concerns\BelongsToLocation;
use App\Modules\Shared\Models\Concerns\ValidatesParentCompany;
use App\Modules\Shared\Models\TenantModel;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * An offer to one customer (HC2): new machines priced from the rate master and, against them, the buyback of some of the customer's installed machines. An
 * approval document graded by the **buyback total** (the money the company gives for old machines); approved before it is sent; while it waits for approval or
 * is approved, its lines, buybacks and money never change — only where it stands.
 *
 * Stages: open (being made and approved) → sent → accepted / declined / expired; cancelled from open or sent.
 *
 * @property int $location_id
 * @property string $offer_number
 * @property int $customer_ledger_id
 * @property string $customer_name
 * @property int|null $owner_id
 * @property Carbon $offer_date
 * @property Carbon $valid_until
 * @property string $place_of_supply
 * @property string $supply_type
 * @property string|null $terms
 * @property string $taxable_value
 * @property string $tax_amount
 * @property string $grand_total
 * @property string $buyback_total
 * @property string $net_payable
 * @property string $stage open|sent|accepted|declined|expired|cancelled
 * @property Carbon|null $sent_at
 * @property Carbon|null $answered_at
 * @property string|null $answer_note
 * @property int|null $lead_id
 */
#[UsePolicy(UpgradeOfferPolicy::class)]
class UpgradeOffer extends TenantModel implements ApprovableDocument
{
    use Approvable, BelongsToLocation, ValidatesParentCompany;

    public const STAGES = ['open' => 'Being made', 'sent' => 'Sent to the customer', 'accepted' => 'Accepted', 'declined' => 'Declined', 'expired' => 'Expired', 'cancelled' => 'Cancelled'];

    /** The offer is over: its machines are free again (or collected). */
    public const ENDED = ['declined', 'expired', 'cancelled'];

    private const MOVING_COLUMNS = ['approval_status', 'approved_by', 'approved_at', 'stage', 'sent_at', 'answered_at', 'answer_note', 'lead_id', 'owner_id', 'updated_by', 'updated_at'];

    protected $attributes = ['stage' => 'open', 'supply_type' => 'intra', 'taxable_value' => '0.00', 'tax_amount' => '0.00', 'grand_total' => '0.00', 'buyback_total' => '0.00', 'net_payable' => '0.00'];

    protected static function booted(): void
    {
        static::updating(function (self $offer) {
            $approval = (string) $offer->getRawOriginal('approval_status');

            if (in_array($approval, ['pending', 'approved'], true) && array_diff(array_keys($offer->getDirty()), self::MOVING_COLUMNS) !== []) {
                throw new LogicException('An upgrade offer that is waiting for approval or approved cannot be changed.');
            }

            if (in_array((string) $offer->getRawOriginal('stage'), ['accepted', ...self::ENDED], true) && $offer->isDirty('stage')) {
                throw new LogicException('An upgrade offer that is accepted, declined, expired or cancelled does not move again.');
            }
        });

        static::deleting(fn () => throw new LogicException('An upgrade offer is never deleted: cancel it instead.'));
    }

    protected function casts(): array
    {
        return [
            'offer_date' => 'date:Y-m-d', 'valid_until' => 'date:Y-m-d', 'sent_at' => 'datetime', 'answered_at' => 'datetime', 'taxable_value' => 'decimal:2', 'tax_amount' => 'decimal:2',
            'grand_total' => 'decimal:2', 'buyback_total' => 'decimal:2', 'net_payable' => 'decimal:2',
        ];
    }

    public function approvalDocumentType(): DocumentType
    {
        return DocumentType::UpgradeOffer;
    }

    public function approvalUrl(): ?string
    {
        return route('installed-base.offers.show', $this);
    }

    /** What approval levels by amount read: the buyback total — the money given for the old machines. */
    public function approvalAmount(): ?string
    {
        return bcadd((string) $this->buyback_total, '0', 2);
    }

    public function approvalTitle(): string
    {
        return "Upgrade offer {$this->offer_number} — {$this->customer_name}, buyback ₹".number_format((float) $this->buyback_total, 2);
    }

    /** Anyone holding `upgrade_offer.approve` (other than the maker) decides. */
    public function defaultApproverRole(): ?string
    {
        return null;
    }

    /** @throws ApprovalStateException */
    public function beforeSubmitForApproval(): void
    {
        if (($problem = app(UpgradeOfferService::class)->problemBeforeApproval($this)) !== null) {
            throw ApprovalStateException::notReady($problem);
        }
    }

    /**
     * What the approver decides on: the customer, the dates, the new machines with their prices and every buyback with its value.
     *
     * @return array<string, mixed>
     */
    protected function approvalFingerprintParts(): array
    {
        return [
            'offer' => Arr::only($this->getAttributes(), ['company_id', 'location_id', 'customer_ledger_id', 'valid_until', 'grand_total', 'buyback_total', 'net_payable']),
            'lines' => $this->items()->get()->map(fn (UpgradeOfferItem $l) => Arr::only($l->getAttributes(), ['line_no', 'item_id', 'unit_id', 'quantity', 'rate', 'total']))->all(),
            'buybacks' => $this->buybacks()->get()->map(fn (UpgradeOfferBuyback $b) => Arr::only($b->getAttributes(), ['line_no', 'installed_machine_id', 'condition', 'buyback_value']))->all(),
        ];
    }

    /** @return BelongsTo<Ledger, $this> */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Ledger::class, 'customer_ledger_id');
    }

    /** @return BelongsTo<User, $this> */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    /** @return BelongsTo<Lead, $this> */
    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }

    /** @return HasMany<UpgradeOfferItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(UpgradeOfferItem::class)->orderBy('line_no');
    }

    /** @return HasMany<UpgradeOfferBuyback, $this> */
    public function buybacks(): HasMany
    {
        return $this->hasMany(UpgradeOfferBuyback::class)->orderBy('line_no');
    }

    public function isOpen(): bool
    {
        return $this->stage === 'open';
    }

    public function isLive(): bool
    {
        return in_array($this->stage, ['open', 'sent'], true);
    }

    /**
     * Sent offers past their valid-until date still without an answer — what `installed-base:expire-offers` closes.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeOverdue(Builder $query, CarbonInterface $today): Builder
    {
        return $query->where('upgrade_offers.stage', 'sent')->where('upgrade_offers.valid_until', '<', $today->toDateString());
    }

    /**
     * Accepted offers with an old machine still to collect — the list's "To collect" filter and its Today tile.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeToCollect(Builder $query): Builder
    {
        return $query->where('upgrade_offers.stage', 'accepted')
            ->whereExists(fn ($q) => $q->from('upgrade_offer_buybacks as b')->whereColumn('b.upgrade_offer_id', 'upgrade_offers.id')->whereNull('b.picked_up_on'));
    }

    protected function companyScopedParents(): array
    {
        return ['customer_ledger_id' => Ledger::class];
    }
}

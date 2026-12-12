<?php

namespace App\Modules\Tenders\Models;

use App\Models\User;
use App\Modules\Masters\Models\Ledger;
use App\Modules\Shared\Contracts\ApprovableDocument;
use App\Modules\Shared\Enums\DocumentType;
use App\Modules\Shared\Exceptions\ApprovalStateException;
use App\Modules\Shared\Models\Concerns\Approvable;
use App\Modules\Shared\Models\Concerns\BelongsToLocation;
use App\Modules\Shared\Models\Concerns\ValidatesParentCompany;
use App\Modules\Shared\Models\TenantModel;
use App\Modules\Tenders\Enums\TenderStage;
use App\Modules\Tenders\Policies\TenderPolicy;
use App\Modules\Tenders\Services\TenderService;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * A bid to a government or private hospital (HC1). An approval document: the bid — its lines, prices and terms — is approved by someone other than the person
 * who priced it, graded by its value, before it may be recorded as submitted. Waiting for approval or approved, the bid never changes (only where it stands,
 * the money tied up in it and the result move); a change before submission is a re-opening (reason, back to draft, approved again).
 *
 * @property int $location_id
 * @property string $tender_number
 * @property string|null $reference_no
 * @property string $portal
 * @property string $buyer_type
 * @property int|null $buyer_ledger_id
 * @property string $buyer_name
 * @property string|null $department
 * @property string|null $buyer_city
 * @property string $place_of_supply
 * @property string $title
 * @property string|null $scope
 * @property int|null $owner_id
 * @property Carbon|null $published_on
 * @property Carbon|null $prebid_at
 * @property Carbon $due_at
 * @property Carbon|null $opens_at
 * @property string|null $estimated_value
 * @property string $emd_amount
 * @property string|null $emd_mode
 * @property string $emd_state
 * @property Carbon|null $emd_paid_on
 * @property string|null $emd_reference
 * @property Carbon|null $emd_valid_until
 * @property Carbon|null $emd_closed_on
 * @property string|null $emd_note
 * @property string $tender_fee
 * @property Carbon|null $tender_fee_paid_on
 * @property string $supply_type
 * @property string $taxable_value
 * @property string $tax_amount
 * @property string $bid_total
 * @property TenderStage $stage
 * @property Carbon $stage_at
 * @property Carbon|null $submitted_at
 * @property int|null $our_rank
 * @property string|null $l1_bidder
 * @property string|null $l1_value
 * @property string|null $award_reference
 * @property Carbon|null $award_date
 * @property string|null $award_value
 * @property Carbon|null $deliver_by
 * @property string|null $pbg_amount
 * @property Carbon|null $pbg_valid_until
 * @property string|null $close_reason
 */
#[UsePolicy(TenderPolicy::class)]
class Tender extends TenantModel implements ApprovableDocument
{
    use Approvable, BelongsToLocation, ValidatesParentCompany;

    public const PORTALS = [
        'gem' => 'GeM (Government e-Marketplace)', 'cppp' => 'CPP Portal (eprocure.gov.in)', 'state' => 'State e-procurement portal',
        'hospital' => 'Hospital’s own tender', 'email' => 'Enquiry by e-mail / letter', 'other' => 'Other',
    ];

    public const BUYER_TYPES = [
        'government_hospital' => 'Government hospital', 'medical_college' => 'Government medical college / AIIMS', 'central_psu' => 'Central PSU / ESIC / railways',
        'defence' => 'Defence / armed forces hospital', 'municipal' => 'Municipal corporation', 'private_hospital' => 'Private hospital',
        'trust_hospital' => 'Trust / charitable hospital', 'other' => 'Other',
    ];

    /** Buyer types that are the public sector (the rest are private). */
    public const GOVERNMENT = ['government_hospital', 'medical_college', 'central_psu', 'defence', 'municipal'];

    public const EMD_MODES = ['dd' => 'Demand draft', 'bg' => 'Bank guarantee', 'online' => 'Paid online', 'exempt' => 'Exempt (MSE / Start-up)'];

    public const EMD_STATES = ['none' => 'Not asked', 'to_pay' => 'To be paid', 'paid' => 'Paid, with the buyer', 'exempt' => 'Exempt', 'refunded' => 'Refunded', 'forfeited' => 'Forfeited'];

    /** The papers a medical equipment bid usually needs: copied onto every new tender, where lines can be added or left unticked. */
    public const STANDARD_CHECKLIST = [
        'Technical compliance statement (point by point)', 'Manufacturer’s authorisation (MAF)', 'Product brochure and data sheets',
        'Quality certificates (ISO 13485 / CE / US FDA / BIS)', 'CDSCO import / manufacturing licence', 'Past supply orders (performance proof)',
        'Turnover certificate from the CA', 'GST, PAN and MSE / Udyam certificates', 'EMD instrument or exemption proof', 'Signed bid / undertaking forms',
    ];

    /** What may change while the bid waits for approval or is approved: where it stands, the money tied up in it and the result — never the bid itself. */
    private const MOVING_COLUMNS = [
        'approval_status', 'approved_by', 'approved_at', 'stage', 'stage_at', 'submitted_at', 'our_rank', 'l1_bidder', 'l1_value', 'award_reference', 'award_date', 'award_value',
        'deliver_by', 'pbg_amount', 'pbg_valid_until', 'close_reason', 'emd_state', 'emd_mode', 'emd_paid_on', 'emd_reference', 'emd_valid_until', 'emd_closed_on', 'emd_note',
        'tender_fee_paid_on', 'owner_id', 'updated_by', 'updated_at',
    ];

    /** A tender has no active/inactive `status`: its stage says where it stands. */
    protected $attributes = ['stage' => 'identified', 'emd_state' => 'none', 'supply_type' => 'intra', 'emd_amount' => '0.00', 'tender_fee' => '0.00', 'taxable_value' => '0.00', 'tax_amount' => '0.00', 'bid_total' => '0.00'];

    protected static function booted(): void
    {
        static::updating(function (self $tender) {
            $approval = (string) $tender->getRawOriginal('approval_status');

            if (in_array($approval, ['pending', 'approved'], true) && array_diff(array_keys($tender->getDirty()), self::MOVING_COLUMNS) !== []) {
                throw new LogicException('A tender bid that is waiting for approval or approved cannot be changed: re-open it first.');
            }

            $from = TenderStage::tryFrom((string) $tender->getRawOriginal('stage'));

            if ($from !== null && $from->isFinal() && $tender->isDirty('stage')) {
                throw new LogicException('A tender that is won, lost, disqualified, dropped or cancelled does not move again.');
            }
        });

        static::deleting(fn () => throw new LogicException('A tender is never deleted: record it as not bidding or cancelled instead.'));
    }

    protected function casts(): array
    {
        return [
            'stage' => TenderStage::class, 'published_on' => 'date:Y-m-d', 'prebid_at' => 'datetime', 'due_at' => 'datetime', 'opens_at' => 'datetime', 'stage_at' => 'datetime',
            'submitted_at' => 'datetime', 'emd_paid_on' => 'date:Y-m-d', 'emd_valid_until' => 'date:Y-m-d', 'emd_closed_on' => 'date:Y-m-d', 'tender_fee_paid_on' => 'date:Y-m-d',
            'award_date' => 'date:Y-m-d', 'deliver_by' => 'date:Y-m-d', 'pbg_valid_until' => 'date:Y-m-d', 'estimated_value' => 'decimal:2', 'emd_amount' => 'decimal:2',
            'tender_fee' => 'decimal:2', 'taxable_value' => 'decimal:2', 'tax_amount' => 'decimal:2', 'bid_total' => 'decimal:2', 'l1_value' => 'decimal:2', 'award_value' => 'decimal:2',
            'pbg_amount' => 'decimal:2', 'our_rank' => 'integer',
        ];
    }

    public function approvalDocumentType(): DocumentType
    {
        return DocumentType::Tender;
    }

    public function approvalUrl(): ?string
    {
        return route('tenders.show', $this);
    }

    /** What approval levels by amount read: the bid's total with GST. */
    public function approvalAmount(): ?string
    {
        return bcadd((string) $this->bid_total, '0', 2);
    }

    public function approvalTitle(): string
    {
        return "Tender bid {$this->tender_number} — {$this->buyer_name}, closes {$this->due_at->format('d-m-Y H:i')}";
    }

    /** Anyone holding `tender.approve` (other than the maker) decides. */
    public function defaultApproverRole(): ?string
    {
        return null;
    }

    /** @throws ApprovalStateException */
    public function beforeSubmitForApproval(): void
    {
        if (($problem = app(TenderService::class)->problemBeforeApproval($this)) !== null) {
            throw ApprovalStateException::notReady($problem);
        }
    }

    /**
     * What the approver decides on: the buyer, the dates, the money asked for and every line with its price — a change after submission is refused at approval.
     *
     * @return array<string, mixed>
     */
    protected function approvalFingerprintParts(): array
    {
        return [
            'tender' => Arr::only($this->getAttributes(), [
                'company_id', 'location_id', 'buyer_type', 'buyer_ledger_id', 'buyer_name', 'place_of_supply', 'title', 'due_at', 'emd_amount', 'tender_fee', 'taxable_value', 'tax_amount', 'bid_total',
            ]),
            'lines' => $this->items()->get()->map(fn (TenderItem $l) => Arr::only($l->getAttributes(), ['line_no', 'item_id', 'unit_id', 'make_model', 'quantity', 'rate', 'gst_rate', 'total']))->all(),
        ];
    }

    /** @return BelongsTo<Ledger, $this> */
    public function buyer(): BelongsTo
    {
        return $this->belongsTo(Ledger::class, 'buyer_ledger_id');
    }

    /** @return BelongsTo<User, $this> */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    /** @return HasMany<TenderItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(TenderItem::class)->orderBy('line_no');
    }

    /** @return HasMany<TenderChecklistLine, $this> */
    public function checklist(): HasMany
    {
        return $this->hasMany(TenderChecklistLine::class)->orderBy('position');
    }

    /** @return HasMany<TenderBidder, $this> */
    public function bidders(): HasMany
    {
        return $this->hasMany(TenderBidder::class)->orderByRaw('`rank` IS NULL, `rank`')->orderBy('quoted_value');
    }

    /** @return HasMany<TenderStageEntry, $this> */
    public function stageHistory(): HasMany
    {
        return $this->hasMany(TenderStageEntry::class)->orderBy('id');
    }

    public function isGovernment(): bool
    {
        return in_array($this->buyer_type, self::GOVERNMENT, true);
    }

    public function isClosedStage(): bool
    {
        return $this->stage->isFinal();
    }

    /** Is the EMD money still with the buyer (paid, not yet back or forfeited)? */
    public function emdOutstanding(): bool
    {
        return $this->emd_state === 'paid';
    }

    /**
     * Bids still to go in whose submission closes within `$days` days (or has closed today without a bid recorded) — the list's "Due soon" filter and the
     * Today tile share it.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeDueSoon(Builder $query, CarbonInterface $now, int $days = 7): Builder
    {
        return $query->whereIn('tenders.stage', ['identified', 'preparing'])
            ->where('tenders.due_at', '>=', $now->copy()->startOfDay())->where('tenders.due_at', '<', $now->copy()->startOfDay()->addDays($days + 1));
    }

    /**
     * EMD paid and still with the buyer — the money the company is waiting to get back.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeEmdOutstanding(Builder $query): Builder
    {
        return $query->where('tenders.emd_state', 'paid');
    }

    /**
     * EMD still with the buyer of a tender that is over — the money to claim back now (the list's "EMD to claim back" filter and its Today tile).
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeEmdToClaim(Builder $query): Builder
    {
        return $query->where('tenders.emd_state', 'paid')->whereIn('tenders.stage', ['won', 'lost', 'disqualified', 'no_bid', 'cancelled']);
    }

    protected function companyScopedParents(): array
    {
        return ['buyer_ledger_id' => Ledger::class];
    }
}

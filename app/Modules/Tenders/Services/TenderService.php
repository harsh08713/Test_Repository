<?php

namespace App\Modules\Tenders\Services;

use App\Models\User;
use App\Modules\CRM\Exceptions\FieldRuleException;
use App\Modules\Masters\Enums\LedgerType;
use App\Modules\Masters\Models\Item;
use App\Modules\Masters\Models\LedgerAddress;
use App\Modules\Masters\Models\State;
use App\Modules\Masters\Models\Unit;
use App\Modules\Masters\Services\ItemLookup;
use App\Modules\Masters\Services\LedgerLookup;
use App\Modules\Masters\Services\UomConverter;
use App\Modules\Sales\Services\TaxService;
use App\Modules\Shared\Enums\DocumentType;
use App\Modules\Shared\Models\Location;
use App\Modules\Shared\Services\ApprovalService;
use App\Modules\Shared\Services\GstRegistrations;
use App\Modules\Shared\Services\NumberSeriesService;
use App\Modules\Shared\Tenancy\TenantContext;
use App\Modules\Tenders\Enums\TenderStage;
use App\Modules\Tenders\Models\Tender;
use App\Modules\Tenders\Models\TenderBidder;
use App\Modules\Tenders\Models\TenderChecklistLine;
use App\Modules\Tenders\Models\TenderItem;
use App\Modules\Tenders\Models\TenderStageEntry;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Tenders — the one door for their data (HC1).
 *
 * A tender is entered for **one branch the person works in**, with the buyer (an approved customer ledger when it is one, otherwise the authority as named on the
 * notice), the portal, the closing date and the money it asks for (EMD, tender fee). Its **lines** are approved, active items (ItemLookup) in a unit the item
 * has, our rate before GST and the item's GST rate; the tax is worked out by TaxService from the branch's state and the buyer's (place of supply), so a bid
 * prices exactly like a quotation. The standard checklist of papers is copied on.
 *
 * The bid is **approved** (ApprovalService, maker–checker, graded by its total) before it may be recorded as submitted; a submission also needs every required
 * paper ticked, the EMD paid or exempt and the fee paid, and is never later than the closing time. Afterwards it moves only forward along TenderStage::next():
 * technical evaluation, price bids opened (our rank, the L1 bidder and rates), won (supply order, delivery date, performance security) or lost / disqualified,
 * or it is dropped (no bid) or cancelled by the buyer — each move with a note in the append-only stage history. The **EMD** is recorded paid, then refunded
 * (after the result) or forfeited. Every change takes the tender's row lock first.
 *
 * Input: ['location_id', 'reference_no', 'portal', 'buyer_type', 'buyer_ledger_id', 'buyer_name', 'department', 'buyer_city', 'place_of_supply' (GST state code),
 *         'title', 'scope', 'owner_id', 'published_on', 'prebid_at', 'due_at', 'opens_at', 'estimated_value', 'emd_amount', 'emd_mode', 'tender_fee', 'remarks',
 *         'items' => [['item_id', 'unit_id', 'quantity', 'rate', 'make_model', 'specification'], …]]
 */
final class TenderService
{
    public const MAX_LINES = 100;

    public const MAX_CHECKLIST = 40;

    public function __construct(
        private readonly TenantContext $tenant,
        private readonly NumberSeriesService $numbers,
        private readonly ItemLookup $items,
        private readonly LedgerLookup $ledgers,
        private readonly UomConverter $units,
        private readonly TaxService $tax,
        private readonly ApprovalService $approvals,
        private readonly GstRegistrations $registrations,
    ) {}

    /**
     * @param  array<string, mixed>  $input
     *
     * @throws ValidationException
     */
    public function create(array $input, User $actor): Tender
    {
        $data = $this->validated($input, $actor, null);

        return DB::transaction(function () use ($data, $actor) {
            $number = $this->numbers->next(DocumentType::Tender, $data['location_id'], now()->startOfDay());   // the number first: requests queue on the series

            $tender = new Tender;
            $tender->forceFill([
                'company_id' => (int) $this->tenant->activeCompanyId(), 'location_id' => $data['location_id'], 'tender_number' => $number,
                'stage' => TenderStage::Identified->value, 'stage_at' => now(), 'emd_state' => $this->emdStateFor($data['header']['emd_amount'], $data['header']['emd_mode'], null),
                'created_by' => $actor->getKey(), 'updated_by' => $actor->getKey(),
            ] + $data['header'] + $data['totals']);
            $tender->save();

            $this->writeLines($tender, $data['lines'], $actor);

            foreach (Tender::STANDARD_CHECKLIST as $i => $name) {
                (new TenderChecklistLine)->forceFill(['company_id' => $tender->company_id, 'tender_id' => $tender->getKey(), 'position' => $i + 1, 'name' => $name, 'required' => true])->save();
            }

            $this->history($tender, null, TenderStage::Identified, 'Entered', $actor);

            activity('tenders')->causedBy($actor)->performedOn($tender)->event('created')
                ->withProperties(['lines' => count($data['lines']), 'bid_total' => (string) $tender->bid_total, 'due_at' => $tender->due_at->toDateTimeString()])->log('created');

            return $tender->refresh();
        }, 3);
    }

    /**
     * Change a bid that is a draft or sent back and has not gone in.
     *
     * @param  array<string, mixed>  $input
     *
     * @throws ValidationException
     * @throws FieldRuleException
     */
    public function update(Tender $tender, array $input, User $actor): Tender
    {
        return DB::transaction(function () use ($tender, $input, $actor) {
            $fresh = $this->lock($tender);

            if (! $fresh->isEditableByWorkflow() || ! $fresh->stage->isBeforeSubmission()) {
                throw new FieldRuleException('A bid that is waiting for approval, approved or already submitted cannot be changed. Re-open an approved one first.');
            }

            $data = $this->validated($input, $actor, $fresh);

            if ($fresh->emd_state === 'paid' && bccomp((string) $fresh->emd_amount, $data['header']['emd_amount'], 2) !== 0) {
                throw ValidationException::withMessages(['emd_amount' => 'The EMD is already paid: its amount cannot change.']);
            }

            $fresh->items()->get()->each->forceDelete();   // outright, not soft: the old lines must free their line numbers
            $fresh->forceFill([
                'location_id' => $data['location_id'], 'updated_by' => $actor->getKey(),
                'emd_state' => $this->emdStateFor($data['header']['emd_amount'], $data['header']['emd_mode'], $fresh->emd_state),
            ] + $data['header'] + $data['totals'])->save();
            $this->writeLines($fresh, $data['lines'], $actor);

            activity('tenders')->causedBy($actor)->performedOn($fresh)->event('updated')
                ->withProperties(['lines' => count($data['lines']), 'bid_total' => (string) $fresh->bid_total])->log('updated');

            return $fresh->refresh();
        }, 3);
    }

    /**
     * What a typed bid comes to, without saving it — the form's live figures and the save share this.
     *
     * @param  array<string, mixed>  $input
     * @return array{lines: list<array<string, mixed>>, totals: array<string, string>, supply_type: string|null, problems: list<string>}
     */
    public function preview(array $input): array
    {
        $location = is_numeric($input['location_id'] ?? null) ? Location::query()->find((int) $input['location_id']) : null;
        $pos = $this->placeOfSupply($input);
        $supply = null;
        $problems = [];

        $registration = $location === null ? null : $this->registrations->forBranch($location);

        if (($registration['problem'] ?? null) !== null) {
            $problems[] = $registration['problem'];
        } elseif ($registration !== null && $pos !== null) {
            try {
                $supply = $this->tax->supplyType($registration['state_code'], $pos);
            } catch (\InvalidArgumentException) {
                $problems[] = 'The branch has no GST state: set it on the branch first.';
            }
        }

        [$lines, $errors, $totals] = $this->priceLines((array) ($input['items'] ?? []), $supply ?? TaxService::INTRA);

        return ['lines' => $lines, 'totals' => $totals, 'supply_type' => $supply, 'problems' => [...$problems, ...array_values($errors)]];
    }

    /** Why the bid cannot be sent for approval right now, or null. */
    public function problemBeforeApproval(Tender $tender): ?string
    {
        if (! $tender->stage->isBeforeSubmission()) {
            return 'Only a bid that has not gone in can be sent for approval.';
        }

        if ($tender->due_at->lessThanOrEqualTo(now())) {
            return 'The tender closed on '.$tender->due_at->format('d-m-Y H:i').': a bid can no longer go in.';
        }

        $lines = $tender->items()->get();

        if ($lines->isEmpty()) {
            return 'Add the items you are bidding for before sending the bid for approval.';
        }

        foreach ($lines as $line) {
            if (bccomp((string) $line->rate, '0', 4) <= 0) {
                return "Line {$line->line_no} ({$line->item_name}) has no rate yet.";
            }

            if ($this->items->usable((int) $line->item_id) === null) {
                return "Line {$line->line_no} ({$line->item_name}) is no longer an approved, active item.";
            }
        }

        return null;
    }

    /**
     * Move a tender to its next stage. What each move needs:
     *  - preparing: nothing (a note);  no_bid / cancelled / disqualified / lost: a reason (3–500);
     *  - submitted: an approved bid, every required paper ticked, the EMD paid or exempt and the fee paid; `submitted_at` (default now) not after the closing time;
     *  - financial: `our_rank` (1 = L1), and when we are not L1 the `l1_bidder` and `l1_value`; optionally `l1_rates` [line id => rate];
     *  - won: `award_reference`, `award_date`, `award_value`, `deliver_by`, optionally `pbg_amount` + `pbg_valid_until`.
     *
     * @param  array<string, mixed>  $input
     *
     * @throws ValidationException
     * @throws FieldRuleException
     */
    public function move(Tender $tender, TenderStage $to, array $input, User $actor): Tender
    {
        return DB::transaction(function () use ($tender, $to, $input, $actor) {
            $fresh = $this->lock($tender);
            $from = $fresh->stage;

            if (! $from->canMoveTo($to)) {
                throw new FieldRuleException("A tender that is “{$from->label()}” cannot be moved to “{$to->label()}”.");
            }

            if ($fresh->isPendingApproval()) {
                throw new FieldRuleException('This bid is waiting for approval: wait for the decision first.');
            }

            $note = trim((string) preg_replace('/\s+/u', ' ', (string) ($input['note'] ?? '')));
            $set = ['stage' => $to->value, 'stage_at' => now(), 'updated_by' => $actor->getKey()];

            if (in_array($to, [TenderStage::NoBid, TenderStage::Cancelled, TenderStage::Disqualified, TenderStage::Lost], true)) {
                if (mb_strlen($note) < 3 || mb_strlen($note) > 500) {
                    throw ValidationException::withMessages(['note' => 'Please say why (3 to 500 characters).']);
                }
                $set['close_reason'] = $note;
            } elseif (mb_strlen($note) > 500) {
                throw ValidationException::withMessages(['note' => 'A note can be at most 500 characters.']);
            }

            $set += match ($to) {
                TenderStage::Submitted => $this->submission($fresh, $input),
                TenderStage::Financial => $this->priceResult($fresh, $input),
                TenderStage::Won => $this->award($fresh, $input),
                default => [],
            };

            // money that was asked for but never paid is no longer owed once the tender is over
            if ($to->isFinal() && $fresh->emd_state === 'to_pay') {
                $set['emd_state'] = 'none';
            }

            $fresh->forceFill($set)->save();
            $this->history($fresh, $from, $to, $note === '' ? null : $note, $actor);

            activity('tenders')->causedBy($actor)->performedOn($fresh)->event('moved')
                ->withProperties(['from' => $from->value, 'to' => $to->value, 'note' => $note === '' ? null : $note])->log('moved');

            return $fresh->refresh();
        }, 3);
    }

    /**
     * The earnest money: `paid` (from "to be paid": the date, the DD / BG / UTR number, a bank guarantee's validity), `refunded` (after the result) or
     * `forfeited` (a reason) — and the tender `fee` paid.
     *
     * @param  array<string, mixed>  $input
     *
     * @throws ValidationException
     * @throws FieldRuleException
     */
    public function recordEmd(Tender $tender, string $action, array $input, User $actor): Tender
    {
        return DB::transaction(function () use ($tender, $action, $input, $actor) {
            $fresh = $this->lock($tender);
            $today = now()->toDateString();
            $on = $this->date((string) ($input['on'] ?? ''), 'on', 'Enter the date.') ?? $today;
            $note = trim((string) preg_replace('/\s+/u', ' ', (string) ($input['note'] ?? '')));

            if ($on > $today) {
                throw ValidationException::withMessages(['on' => 'The date cannot be in the future.']);
            }

            if (mb_strlen($note) > 300) {
                throw ValidationException::withMessages(['note' => 'A note can be at most 300 characters.']);
            }

            $set = match ($action) {
                'paid' => (function () use ($fresh, $input, $on) {
                    if ($fresh->emd_state !== 'to_pay') {
                        throw new FieldRuleException('There is no EMD waiting to be paid on this tender.');
                    }

                    $reference = trim((string) ($input['reference'] ?? ''));

                    if (mb_strlen($reference) < 3 || mb_strlen($reference) > 100) {
                        throw ValidationException::withMessages(['reference' => 'Enter the DD, bank guarantee or payment reference (3 to 100 characters).']);
                    }

                    $valid = $this->date((string) ($input['valid_until'] ?? ''), 'valid_until', 'Enter a valid date.');

                    if ($fresh->emd_mode === 'bg' && ($valid === null || $valid < $on)) {
                        throw ValidationException::withMessages(['valid_until' => 'Say until when the bank guarantee is valid (not before it was given).']);
                    }

                    return ['emd_state' => 'paid', 'emd_paid_on' => $on, 'emd_reference' => $reference, 'emd_valid_until' => $valid];
                })(),
                'refunded' => (function () use ($fresh, $on) {
                    if ($fresh->emd_state !== 'paid') {
                        throw new FieldRuleException('Only an EMD that was paid can come back.');
                    }

                    if (! $fresh->stage->isFinal()) {
                        throw new FieldRuleException('The EMD comes back after the result: record the result of the tender first.');
                    }

                    if ($on < $fresh->emd_paid_on->toDateString()) {
                        throw ValidationException::withMessages(['on' => 'It cannot come back before it was paid.']);
                    }

                    return ['emd_state' => 'refunded', 'emd_closed_on' => $on];
                })(),
                'forfeited' => (function () use ($fresh, $on, $note) {
                    if ($fresh->emd_state !== 'paid') {
                        throw new FieldRuleException('Only an EMD that was paid can be forfeited.');
                    }

                    if (mb_strlen($note) < 3) {
                        throw ValidationException::withMessages(['note' => 'Please say why the EMD was forfeited.']);
                    }

                    return ['emd_state' => 'forfeited', 'emd_closed_on' => $on];
                })(),
                'fee' => (function () use ($fresh, $on) {
                    if (bccomp((string) $fresh->tender_fee, '0', 2) <= 0 || $fresh->tender_fee_paid_on !== null) {
                        throw new FieldRuleException('There is no tender fee waiting to be paid.');
                    }

                    return ['tender_fee_paid_on' => $on];
                })(),
                default => throw new FieldRuleException('Unknown EMD action.'),
            };

            if ($note !== '' && $action !== 'fee') {
                $set['emd_note'] = $note;
            }

            $fresh->forceFill($set + ['updated_by' => $actor->getKey()])->save();

            activity('tenders')->causedBy($actor)->performedOn($fresh)->event('emd_'.$action)->withProperties(['on' => $on, 'amount' => (string) ($action === 'fee' ? $fresh->tender_fee : $fresh->emd_amount)])->log('emd '.$action);

            return $fresh->refresh();
        }, 3);
    }

    /** Tick (or untick) a paper of the checklist. @throws FieldRuleException */
    public function tick(Tender $tender, int $lineId, bool $done, User $actor): void
    {
        DB::transaction(function () use ($tender, $lineId, $done, $actor) {
            $fresh = $this->lock($tender);
            $this->assertOpen($fresh);
            $line = TenderChecklistLine::query()->where('tender_id', $fresh->getKey())->whereKey($lineId)->lockForUpdate()->first()
                ?? throw new FieldRuleException('That paper is not on this tender’s checklist.');

            if ($line->isDone() === $done) {
                return;
            }

            $line->forceFill(['done_at' => $done ? now() : null, 'done_by' => $done ? $actor->getKey() : null])->save();
            activity('tenders')->causedBy($actor)->performedOn($fresh)->event($done ? 'paper_ready' : 'paper_unticked')->withProperties(['paper' => $line->name])->log('checklist');
        }, 3);
    }

    /**
     * Add a paper to the checklist, or say whether one is required.
     *
     * @throws ValidationException
     * @throws FieldRuleException
     */
    public function addPaper(Tender $tender, string $name, bool $required, User $actor): void
    {
        $name = trim((string) preg_replace('/\s+/u', ' ', $name));

        if (mb_strlen($name) < 3 || mb_strlen($name) > 150) {
            throw ValidationException::withMessages(['paper' => 'Name the paper (3 to 150 characters).']);
        }

        DB::transaction(function () use ($tender, $name, $required, $actor) {
            $fresh = $this->lock($tender);
            $this->assertOpen($fresh);
            $lines = TenderChecklistLine::query()->where('tender_id', $fresh->getKey())->get();

            if ($lines->count() >= self::MAX_CHECKLIST) {
                throw new FieldRuleException('A checklist can have at most '.self::MAX_CHECKLIST.' papers.');
            }

            if ($lines->contains(fn (TenderChecklistLine $l) => mb_strtolower($l->name) === mb_strtolower($name))) {
                throw ValidationException::withMessages(['paper' => 'That paper is already on the list.']);
            }

            (new TenderChecklistLine)->forceFill([
                'company_id' => $fresh->company_id, 'tender_id' => $fresh->getKey(), 'position' => (int) $lines->max('position') + 1, 'name' => $name, 'required' => $required,
            ])->save();
            activity('tenders')->causedBy($actor)->performedOn($fresh)->event('paper_added')->withProperties(['paper' => $name, 'required' => $required])->log('checklist');
        }, 3);
    }

    /** @throws FieldRuleException */
    public function setRequired(Tender $tender, int $lineId, bool $required, User $actor): void
    {
        DB::transaction(function () use ($tender, $lineId, $required, $actor) {
            $fresh = $this->lock($tender);
            $this->assertOpen($fresh);
            $line = TenderChecklistLine::query()->where('tender_id', $fresh->getKey())->whereKey($lineId)->first()
                ?? throw new FieldRuleException('That paper is not on this tender’s checklist.');
            $line->forceFill(['required' => $required])->save();
            activity('tenders')->causedBy($actor)->performedOn($fresh)->event($required ? 'paper_required' : 'paper_not_required')->withProperties(['paper' => $line->name])->log('checklist');
        }, 3);
    }

    /**
     * Record another firm's bid, as published when the bids were opened.
     *
     * @param  array<string, mixed>  $input  ['name', 'quoted_value', 'rank', 'qualified', 'note']
     *
     * @throws ValidationException
     * @throws FieldRuleException
     */
    public function addBidder(Tender $tender, array $input, User $actor): TenderBidder
    {
        $name = trim((string) preg_replace('/\s+/u', ' ', (string) ($input['name'] ?? '')));
        $value = trim((string) ($input['quoted_value'] ?? ''));
        $rank = trim((string) ($input['rank'] ?? ''));
        $note = trim((string) ($input['note'] ?? ''));
        $errors = [];

        if (mb_strlen($name) < 2 || mb_strlen($name) > 200) {
            $errors['bidder.name'] = 'Name the firm (2 to 200 characters).';
        }

        if ($value !== '' && ! $this->isMoney($value)) {
            $errors['bidder.quoted_value'] = 'Enter what it quoted, in rupees.';
        }

        if ($rank !== '' && (! ctype_digit($rank) || (int) $rank < 1 || (int) $rank > 99)) {
            $errors['bidder.rank'] = 'The rank is a number from 1 (L1) to 99.';
        }

        if (mb_strlen($note) > 300) {
            $errors['bidder.note'] = 'A note can be at most 300 characters.';
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return DB::transaction(function () use ($tender, $name, $value, $rank, $note, $input, $actor) {
            $fresh = $this->lock($tender);
            $this->assertOpen($fresh);

            if ($fresh->stage->isBeforeSubmission()) {
                throw new FieldRuleException('The other bidders are known once the bids are opened: record the submission first.');
            }

            if (TenderBidder::query()->where('tender_id', $fresh->getKey())->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->exists()) {
                throw ValidationException::withMessages(['bidder.name' => 'That firm is already on the list.']);
            }

            $bidder = new TenderBidder;
            $bidder->forceFill([
                'company_id' => $fresh->company_id, 'tender_id' => $fresh->getKey(), 'name' => $name, 'quoted_value' => $value === '' ? null : bcadd($value, '0', 2),
                'rank' => $rank === '' ? null : (int) $rank, 'qualified' => (bool) ($input['qualified'] ?? true), 'note' => $note === '' ? null : $note, 'created_by' => $actor->getKey(),
            ])->save();
            activity('tenders')->causedBy($actor)->performedOn($fresh)->event('bidder_added')->withProperties(['bidder' => $name, 'quoted_value' => $bidder->quoted_value])->log('bidders');

            return $bidder;
        }, 3);
    }

    /** @throws FieldRuleException */
    public function removeBidder(Tender $tender, int $bidderId, User $actor): void
    {
        DB::transaction(function () use ($tender, $bidderId, $actor) {
            $fresh = $this->lock($tender);
            $this->assertOpen($fresh);
            $bidder = TenderBidder::query()->where('tender_id', $fresh->getKey())->whereKey($bidderId)->first()
                ?? throw new FieldRuleException('That firm is not on this tender.');
            $bidder->delete();
            activity('tenders')->causedBy($actor)->performedOn($fresh)->event('bidder_removed')->withProperties(['bidder' => $bidder->name])->log('bidders');
        }, 3);
    }

    /**
     * Re-open an approved bid that has not gone in, so it can be changed (and approved again).
     *
     * @throws FieldRuleException
     * @throws ValidationException
     */
    public function reopen(Tender $tender, string $reason, User $actor): Tender
    {
        $reason = trim((string) preg_replace('/\s+/u', ' ', $reason));

        if (mb_strlen($reason) < 3 || mb_strlen($reason) > 500) {
            throw ValidationException::withMessages(['reason' => 'Please say what has to change (3 to 500 characters).']);
        }

        return DB::transaction(function () use ($tender, $reason, $actor) {
            $fresh = $this->lock($tender);

            if (! $fresh->isApproved() || ! $fresh->stage->isBeforeSubmission()) {
                throw new FieldRuleException('Only an approved bid that has not gone in can be re-opened.');
            }

            $this->approvals->reopen($fresh, $actor, $reason);

            return $fresh->refresh();
        }, 3);
    }

    // ---- internals ------------------------------------------------------------------------------------------------

    private function lock(Tender $tender): Tender
    {
        return Tender::query()->lockForUpdate()->findOrFail($tender->getKey());
    }

    /** @throws FieldRuleException */
    private function assertOpen(Tender $tender): void
    {
        if ($tender->stage->isFinal()) {
            throw new FieldRuleException('This tender is '.mb_strtolower($tender->stage->label()).': it no longer changes.');
        }
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     *
     * @throws FieldRuleException
     * @throws ValidationException
     */
    private function submission(Tender $tender, array $input): array
    {
        if (! $tender->isApproved()) {
            throw new FieldRuleException('The bid must be approved before it is submitted.');
        }

        $missing = TenderChecklistLine::query()->where('tender_id', $tender->getKey())->where('required', true)->whereNull('done_at')->pluck('name');

        if ($missing->isNotEmpty()) {
            throw new FieldRuleException('These papers are not ready yet: '.$missing->implode(', ').'.');
        }

        if (in_array($tender->emd_state, ['to_pay'], true)) {
            throw new FieldRuleException('The EMD has not been paid yet: record it first.');
        }

        if (bccomp((string) $tender->tender_fee, '0', 2) > 0 && $tender->tender_fee_paid_on === null) {
            throw new FieldRuleException('The tender fee has not been paid yet: record it first.');
        }

        $at = $this->dateTime((string) ($input['submitted_at'] ?? ''), 'submitted_at', 'Enter when the bid was submitted.') ?? now()->toImmutable();

        if ($at->greaterThan(now())) {
            throw ValidationException::withMessages(['submitted_at' => 'The bid cannot have been submitted in the future.']);
        }

        if ($at->greaterThan($tender->due_at)) {
            throw ValidationException::withMessages(['submitted_at' => 'The tender closed at '.$tender->due_at->format('d-m-Y H:i').': a bid after that is not accepted.']);
        }

        return ['submitted_at' => $at];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    private function priceResult(Tender $tender, array $input): array
    {
        $rank = trim((string) ($input['our_rank'] ?? ''));
        $bidder = trim((string) preg_replace('/\s+/u', ' ', (string) ($input['l1_bidder'] ?? '')));
        $value = trim((string) ($input['l1_value'] ?? ''));
        $errors = [];

        if (! ctype_digit($rank) || (int) $rank < 1 || (int) $rank > 99) {
            $errors['our_rank'] = 'Say where our bid stood: 1 for L1, 2 for L2 and so on.';
        }

        $weAreL1 = ctype_digit($rank) && (int) $rank === 1;

        if (! $weAreL1 && (mb_strlen($bidder) < 2 || mb_strlen($bidder) > 200)) {
            $errors['l1_bidder'] = 'Name the L1 bidder.';
        }

        if (! $weAreL1 && ! $this->isMoney($value)) {
            $errors['l1_value'] = 'Enter what the L1 bidder quoted, in rupees.';
        }

        $rates = [];

        foreach ((array) ($input['l1_rates'] ?? []) as $lineId => $rate) {
            $rate = trim((string) $rate);

            if ($rate === '') {
                continue;
            }

            if (preg_match('/^\d{1,11}(\.\d{1,4})?$/', $rate) !== 1) {
                $errors["l1_rates.$lineId"] = 'Enter a rate in rupees, up to 4 decimals.';

                continue;
            }

            $rates[(int) $lineId] = $rate;
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        foreach (TenderItem::query()->where('tender_id', $tender->getKey())->get() as $line) {
            $l1 = $weAreL1 ? (string) $line->rate : ($rates[$line->id] ?? null);

            if ($l1 !== null) {
                $line->forceFill(['l1_rate' => $l1])->save();
            }
        }

        return [
            'our_rank' => (int) $rank,
            'l1_bidder' => $weAreL1 ? $tender->company?->name : $bidder,
            'l1_value' => $weAreL1 ? (string) $tender->bid_total : bcadd($value, '0', 2),
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    private function award(Tender $tender, array $input): array
    {
        $reference = trim((string) ($input['award_reference'] ?? ''));
        $value = trim((string) ($input['award_value'] ?? ''));
        $pbg = trim((string) ($input['pbg_amount'] ?? ''));
        $errors = [];

        if (mb_strlen($reference) < 3 || mb_strlen($reference) > 100) {
            $errors['award_reference'] = 'Enter the supply order (or purchase order) number.';
        }

        $date = $this->date((string) ($input['award_date'] ?? ''), 'award_date', 'Enter the date of the supply order.');
        $deliver = $this->date((string) ($input['deliver_by'] ?? ''), 'deliver_by', 'Enter the date delivery is due by.');
        $pbgUntil = $this->date((string) ($input['pbg_valid_until'] ?? ''), 'pbg_valid_until', 'Enter a valid date.');

        if ($date === null) {
            $errors['award_date'] = 'Enter the date of the supply order.';
        } elseif ($date > now()->toDateString()) {
            $errors['award_date'] = 'The order cannot be dated in the future.';
        } elseif ($tender->submitted_at !== null && $date < $tender->submitted_at->toDateString()) {
            $errors['award_date'] = 'The order cannot come before the bid was submitted.';
        }

        if ($deliver === null) {
            $errors['deliver_by'] = 'Enter the date delivery is due by.';
        } elseif ($date !== null && $deliver < $date) {
            $errors['deliver_by'] = 'Delivery cannot be due before the order.';
        }

        if (! $this->isMoney($value) || bccomp($value, '0', 2) <= 0) {
            $errors['award_value'] = 'Enter the value of the supply order, in rupees.';
        }

        if ($pbg !== '' && ! $this->isMoney($pbg)) {
            $errors['pbg_amount'] = 'Enter the performance guarantee in rupees, or leave it blank.';
        } elseif ($pbg !== '' && bccomp($pbg, '0', 2) > 0 && ($pbgUntil === null || ($date !== null && $pbgUntil < $date))) {
            $errors['pbg_valid_until'] = 'Say until when the performance guarantee is valid.';
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return [
            'award_reference' => $reference, 'award_date' => $date, 'award_value' => bcadd($value, '0', 2), 'deliver_by' => $deliver,
            'pbg_amount' => $pbg === '' ? null : bcadd($pbg, '0', 2), 'pbg_valid_until' => $pbg === '' ? null : $pbgUntil,
            'our_rank' => $tender->our_rank ?? 1,
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{location_id: int, header: array<string, mixed>, totals: array<string, string>, lines: list<array<string, mixed>>}
     *
     * @throws ValidationException
     */
    private function validated(array $input, User $actor, ?Tender $existing): array
    {
        $errors = [];
        $companyId = (int) $this->tenant->activeCompanyId();
        $today = now()->toDateString();

        // branch
        $locationId = is_numeric($input['location_id'] ?? null) ? (int) $input['location_id'] : 0;
        $location = Location::query()->whereKey($locationId)->where('status', 'active')->first();
        $reach = $this->tenant->accessibleLocationIdsFor($actor, $companyId);

        if ($location === null || ($reach !== null && ! in_array($locationId, $reach, true))) {
            $errors['location_id'] = 'Choose a branch you work in.';
        } elseif (preg_match('/^\d{2}$/', (string) $location->state_code) !== 1) {
            $errors['location_id'] = 'This branch has no GST state code: set it on the branch first.';
        } elseif (($problem = $this->registrations->forBranch($location)['problem']) !== null) {
            $errors['location_id'] = $problem;
        }

        // what kind of tender, where from
        $portal = (string) ($input['portal'] ?? '');
        $buyerType = (string) ($input['buyer_type'] ?? '');

        if (! array_key_exists($portal, Tender::PORTALS)) {
            $errors['portal'] = 'Choose where the tender was published.';
        }

        if (! array_key_exists($buyerType, Tender::BUYER_TYPES)) {
            $errors['buyer_type'] = 'Choose what kind of buyer it is.';
        }

        // the buyer: an approved customer, or the authority as named
        $ledgerId = null;
        $buyerName = trim((string) preg_replace('/\s+/u', ' ', (string) ($input['buyer_name'] ?? '')));

        if (($input['buyer_ledger_id'] ?? '') !== '' && ($input['buyer_ledger_id'] ?? null) !== null) {
            $ledger = is_numeric($input['buyer_ledger_id']) ? $this->ledgers->usable((int) $input['buyer_ledger_id'], LedgerType::Customer) : null;

            if ($ledger === null) {
                $errors['buyer_ledger_id'] = 'Choose an approved, active customer, or leave it blank and name the buyer.';
            } else {
                $ledgerId = (int) $ledger->getKey();
                $buyerName = $buyerName === '' ? $ledger->name : $buyerName;
            }
        }

        if (mb_strlen($buyerName) < 3 || mb_strlen($buyerName) > 200) {
            $errors['buyer_name'] = 'Name the tendering authority (3 to 200 characters).';
        }

        $pos = $this->placeOfSupply(['buyer_ledger_id' => $ledgerId, 'place_of_supply' => $input['place_of_supply'] ?? '']);

        if ($pos === null) {
            $errors['place_of_supply'] = 'Choose the state the goods go to (the place of supply).';
        }

        $texts = [];

        foreach (['reference_no' => [0, 100], 'department' => [0, 150], 'buyer_city' => [0, 100], 'title' => [5, 300], 'scope' => [0, 5000], 'remarks' => [0, 1000]] as $field => [$min, $max]) {
            $texts[$field] = trim((string) ($field === 'scope' || $field === 'remarks' ? ($input[$field] ?? '') : preg_replace('/\s+/u', ' ', (string) ($input[$field] ?? ''))));

            if (($min > 0 || $texts[$field] !== '') && (mb_strlen($texts[$field]) < $min || mb_strlen($texts[$field]) > $max)) {
                $errors[$field] = $field === 'title' ? 'Say what the tender is for (5 to 300 characters).' : "At most {$max} characters.";
            }
        }

        // who handles it: someone of this company who works at the branch and may work tenders
        $ownerId = null;

        if (($input['owner_id'] ?? '') !== '' && ($input['owner_id'] ?? null) !== null) {
            $owner = is_numeric($input['owner_id']) ? User::query()->whereKey((int) $input['owner_id'])->where('is_active', true)->first() : null;
            $ownerReach = $owner === null ? [] : $this->tenant->accessibleLocationIdsFor($owner, $companyId);

            if ($owner === null || ! $this->tenant->userCanAccessCompany($owner, $companyId) || ($ownerReach !== null && ! in_array($locationId, $ownerReach, true)) || ! $owner->can('tender.edit')) {
                $errors['owner_id'] = 'Choose someone who works at this branch and handles tenders.';
            } else {
                $ownerId = (int) $owner->getKey();
            }
        }

        // dates
        $published = $this->collect($errors, fn () => $this->date((string) ($input['published_on'] ?? ''), 'published_on', 'Enter a valid date.'));
        $prebid = $this->collect($errors, fn () => $this->dateTime((string) ($input['prebid_at'] ?? ''), 'prebid_at', 'Enter a valid date and time.'));
        $due = $this->collect($errors, fn () => $this->dateTime((string) ($input['due_at'] ?? ''), 'due_at', 'Enter when bid submission closes.'));
        $opens = $this->collect($errors, fn () => $this->dateTime((string) ($input['opens_at'] ?? ''), 'opens_at', 'Enter a valid date and time.'));

        if ($due === null && ! isset($errors['due_at'])) {
            $errors['due_at'] = 'Enter when bid submission closes.';
        }

        if ($published !== null && $published > $today) {
            $errors['published_on'] = 'The tender cannot have been published in the future.';
        }

        if ($due !== null && $due->lessThanOrEqualTo(now())) {
            $errors['due_at'] = 'This tender has already closed: a bid can no longer go in.';
        }

        if ($due !== null && $prebid !== null && $prebid->greaterThan($due)) {
            $errors['prebid_at'] = 'The pre-bid meeting is before the closing time.';
        }

        if ($due !== null && $opens !== null && $opens->lessThan($due)) {
            $errors['opens_at'] = 'Bids are opened after submission closes.';
        }

        if ($due !== null && $published !== null && $due->toDateString() < $published) {
            $errors['due_at'] = 'The tender cannot close before it was published.';
        }

        // money asked for
        $money = [];

        foreach (['estimated_value' => true, 'emd_amount' => false, 'tender_fee' => false] as $field => $nullable) {
            $value = trim((string) ($input[$field] ?? ''));

            if ($value === '') {
                $money[$field] = $nullable ? null : '0.00';
            } elseif (! $this->isMoney($value)) {
                $errors[$field] = 'Enter an amount in rupees, up to 2 decimals.';
            } else {
                $money[$field] = bcadd($value, '0', 2);
            }
        }

        $emdMode = (string) ($input['emd_mode'] ?? '');

        if (bccomp($money['emd_amount'] ?? '0', '0', 2) > 0) {
            if (! array_key_exists($emdMode, Tender::EMD_MODES)) {
                $errors['emd_mode'] = 'Say how the EMD is given: demand draft, bank guarantee, online, or exempt.';
            }
        } else {
            $emdMode = '';
        }

        // the lines
        $supply = TaxService::INTRA;

        $registeredState = $location === null ? '' : $this->registrations->forBranch($location)['state_code'];

        if ($pos !== null && preg_match('/^\d{2}$/', $registeredState) === 1) {
            $supply = $this->tax->supplyType($registeredState, $pos);
        }

        [$lines, $lineErrors, $totals] = $this->priceLines((array) ($input['items'] ?? []), $supply);
        $errors += $lineErrors;

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return [
            'location_id' => $locationId,
            'header' => [
                'reference_no' => $texts['reference_no'] ?: null, 'portal' => $portal, 'buyer_type' => $buyerType, 'buyer_ledger_id' => $ledgerId, 'buyer_name' => $buyerName,
                'department' => $texts['department'] ?: null, 'buyer_city' => $texts['buyer_city'] ?: null, 'place_of_supply' => $pos, 'title' => $texts['title'],
                'scope' => $texts['scope'] ?: null, 'remarks' => $texts['remarks'] ?: null, 'owner_id' => $ownerId ?? ($existing === null ? $actor->getKey() : $existing->owner_id),
                'published_on' => $published, 'prebid_at' => $prebid, 'due_at' => $due, 'opens_at' => $opens,
                'estimated_value' => $money['estimated_value'], 'emd_amount' => $money['emd_amount'], 'emd_mode' => $emdMode === '' ? null : $emdMode, 'tender_fee' => $money['tender_fee'],
            ],
            'totals' => ['supply_type' => $supply, 'taxable_value' => $totals['taxable'], 'tax_amount' => $totals['tax'], 'bid_total' => $totals['grand_total']],
            'lines' => array_map(fn (array $l) => array_diff_key($l, ['label' => 1]), $lines),
        ];
    }

    /**
     * Price typed lines: each an approved, active item, once, in a unit it has, a quantity it accepts and our rate (blank = not priced yet, 0).
     *
     * @param  array<int|string, mixed>  $rows
     * @return array{0: list<array<string, mixed>>, 1: array<string, string>, 2: array<string, string>}
     */
    private function priceLines(array $rows, string $supply): array
    {
        $rows = array_values($rows);
        $lines = [];
        $errors = [];
        $figures = [];
        $seen = [];

        if (count($rows) > self::MAX_LINES) {
            $errors['items'] = 'A bid can have at most '.self::MAX_LINES.' lines.';
        }

        foreach (array_slice($rows, 0, self::MAX_LINES) as $i => $row) {
            $row = (array) $row;
            $key = "items.$i";

            if (trim((string) ($row['item_id'] ?? '')) === '' && trim((string) ($row['quantity'] ?? '')) === '' && trim((string) ($row['rate'] ?? '')) === '') {
                continue;   // an empty row the form left open
            }

            $item = is_numeric($row['item_id'] ?? null) ? $this->items->usable((int) $row['item_id']) : null;

            if ($item === null) {
                $errors["$key.item_id"] = 'Choose an approved, active item.';

                continue;
            }

            if (isset($seen[$item->getKey()])) {
                $errors["$key.item_id"] = 'This item is already on line '.$seen[$item->getKey()].': enter each item once.';

                continue;
            }

            $seen[$item->getKey()] = $i + 1;
            $unit = is_numeric($row['unit_id'] ?? null) ? $this->unitOf($item, (int) $row['unit_id']) : null;

            if ($unit === null) {
                $errors["$key.unit_id"] = 'Choose one of the units this item has.';

                continue;
            }

            if ($item->gst_rate === null) {
                $errors["$key.item_id"] = 'This item has no GST rate: set it on the item first.';

                continue;
            }

            $quantity = trim((string) ($row['quantity'] ?? ''));
            $rate = trim((string) ($row['rate'] ?? ''));
            $rate = $rate === '' ? '0' : $rate;
            $make = trim((string) preg_replace('/\s+/u', ' ', (string) ($row['make_model'] ?? '')));
            $spec = trim((string) preg_replace('/\s+/u', ' ', (string) ($row['specification'] ?? '')));

            if (preg_match('/^\d{1,12}(\.\d{1,3})?$/', $quantity) !== 1 || bccomp($quantity, '0', 3) <= 0) {
                $errors["$key.quantity"] = 'Enter a quantity greater than zero, with up to 3 decimals.';
            } elseif (! $this->units->accepts($unit, $quantity)) {
                $errors["$key.quantity"] = "{$unit->name} cannot be split: enter a whole number.";
            }

            if (preg_match('/^\d{1,11}(\.\d{1,4})?$/', $rate) !== 1) {
                $errors["$key.rate"] = 'Enter our rate before GST, in rupees (up to 4 decimals).';
            }

            if (mb_strlen($make) > 150) {
                $errors["$key.make_model"] = 'At most 150 characters.';
            }

            if (mb_strlen($spec) > 500) {
                $errors["$key.specification"] = 'At most 500 characters.';
            }

            if (isset($errors["$key.quantity"]) || isset($errors["$key.rate"]) || isset($errors["$key.make_model"]) || isset($errors["$key.specification"])) {
                continue;
            }

            $quantity = bcadd($quantity, '0', 3);
            $gst = bcadd((string) $item->gst_rate, '0', 2);
            $line = $this->tax->line($quantity, $rate, '0', $gst, $supply);
            $figures[] = $line;

            $lines[] = [
                'item_id' => $item->getKey(), 'unit_id' => $unit->getKey(), 'item_name' => $item->name, 'label' => trim($item->code.' · '.$item->name),
                'make_model' => $make === '' ? null : $make, 'specification' => $spec === '' ? null : $spec,
                'quantity' => $quantity, 'rate' => bcadd($rate, '0', 4), 'gst_rate' => $gst, 'taxable' => $line['taxable'], 'tax' => $line['tax'], 'total' => $line['total'],
            ];
        }

        $document = $this->tax->document($figures);

        return [$lines, $errors, ['taxable' => $document['taxable'], 'tax' => $document['tax'], 'round_off' => $document['round_off'], 'grand_total' => $document['grand_total']]];
    }

    /**
     * The place of supply: the one chosen, else the buyer ledger's default billing address's state. Null when neither says.
     *
     * @param  array<string, mixed>  $input
     */
    private function placeOfSupply(array $input): ?string
    {
        $code = trim((string) ($input['place_of_supply'] ?? ''));

        if (preg_match('/^\d{2}$/', $code) === 1) {
            return State::query()->where('gst_code', $code)->exists() ? $code : null;
        }

        $ledgerId = $input['buyer_ledger_id'] ?? null;

        if (! is_numeric($ledgerId)) {
            return null;
        }

        $stateId = LedgerAddress::query()->where('ledger_id', (int) $ledgerId)->orderByDesc('is_default_billing')->orderBy('id')->value('state_id');
        $gst = $stateId === null ? null : State::query()->whereKey($stateId)->value('gst_code');

        return is_string($gst) && $gst !== '' ? $gst : null;
    }

    private function emdStateFor(string $amount, ?string $mode, ?string $current): string
    {
        if (in_array($current, ['paid', 'refunded', 'forfeited'], true)) {
            return $current;
        }

        if (bccomp($amount, '0', 2) <= 0) {
            return 'none';
        }

        return $mode === 'exempt' ? 'exempt' : 'to_pay';
    }

    private function unitOf(Item $item, int $unitId): ?Unit
    {
        if ($unitId === (int) $item->base_unit_id) {
            return $item->baseUnit;
        }

        return $item->uoms->firstWhere('unit_id', $unitId)?->unit;
    }

    /** @param  list<array<string, mixed>>  $lines */
    private function writeLines(Tender $tender, array $lines, User $actor): void
    {
        foreach ($lines as $i => $l) {
            (new TenderItem)->forceFill([
                'company_id' => (int) $tender->company_id, 'tender_id' => $tender->getKey(), 'line_no' => $i + 1, 'created_by' => $actor->getKey(), 'updated_by' => $actor->getKey(),
            ] + $l)->save();
        }
    }

    private function history(Tender $tender, ?TenderStage $from, TenderStage $to, ?string $note, User $actor): void
    {
        (new TenderStageEntry)->forceFill([
            'company_id' => $tender->company_id, 'tender_id' => $tender->getKey(), 'from_stage' => $from?->value, 'to_stage' => $to->value, 'note' => $note,
            'user_id' => $actor->getKey(), 'created_at' => now(),
        ])->save();
    }

    private function isMoney(string $value): bool
    {
        return preg_match('/^\d{1,13}(\.\d{1,2})?$/', $value) === 1;
    }

    /**
     * Run a parser that may throw a validation error and keep its message instead.
     *
     * @template T
     *
     * @param  array<string, string>  $errors
     * @param  callable(): T  $parse
     * @return T|null
     *
     * @param-out array<string, string> $errors
     */
    private function collect(array &$errors, callable $parse): mixed
    {
        try {
            return $parse();
        } catch (ValidationException $e) {
            foreach ($e->errors() as $field => $messages) {
                $errors[(string) $field] = (string) ($messages[0] ?? '');
            }

            return null;
        }
    }

    /** A Y-m-d date, or null when blank. @throws ValidationException */
    private function date(string $value, string $field, string $message): ?string
    {
        $value = trim($value);

        if ($value === '') {
            return null;
        }

        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        if ($parsed === false || $parsed->format('Y-m-d') !== $value) {
            throw ValidationException::withMessages([$field => $message]);
        }

        return $value;
    }

    /** A date and time from a form (Y-m-d\TH:i or Y-m-d H:i[:s]), or null when blank. @throws ValidationException */
    private function dateTime(string $value, string $field, string $message): ?CarbonImmutable
    {
        $value = trim(str_replace('T', ' ', $value));

        if ($value === '') {
            return null;
        }

        foreach (['Y-m-d H:i', 'Y-m-d H:i:s'] as $format) {
            $parsed = \DateTimeImmutable::createFromFormat('!'.$format, $value);

            if ($parsed !== false && $parsed->format($format) === $value) {
                return CarbonImmutable::instance($parsed);
            }
        }

        throw ValidationException::withMessages([$field => $message]);
    }
}

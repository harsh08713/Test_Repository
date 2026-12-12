<?php

namespace App\Modules\Procurement\Services;

use App\Models\User;
use App\Modules\CRM\Exceptions\FieldRuleException;
use App\Modules\Masters\Enums\LedgerType;
use App\Modules\Masters\Exceptions\UomException;
use App\Modules\Masters\Models\Item;
use App\Modules\Masters\Models\Unit;
use App\Modules\Masters\Services\ItemLookup;
use App\Modules\Masters\Services\LedgerLookup;
use App\Modules\Masters\Services\UomConverter;
use App\Modules\Procurement\Models\PurchaseOrder;
use App\Modules\Procurement\Models\PurchaseRequisition;
use App\Modules\Procurement\Models\Rfq;
use App\Modules\Procurement\Models\RfqItem;
use App\Modules\Procurement\Models\RfqQuoteLine;
use App\Modules\Procurement\Models\RfqSupplier;
use App\Modules\Shared\Enums\DocumentType;
use App\Modules\Shared\Models\Location;
use App\Modules\Shared\Services\NumberSeriesService;
use App\Modules\Shared\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Requests for quotation — the one door for their data (lines, suppliers, quotations, the decision).
 *
 * A request asks **approved, active suppliers** (LedgerLookup, up to ten, each once) to price **approved, active items** (ItemLookup, each once, in a unit the item has)
 * for **one branch the person works in**, by a reply-by date. A line may stand for a line of an approved, open requisition (same branch and item, no more than is
 * still open). **Sending** fixes the lines; from then on the suppliers' answers are recorded (`recordQuote` / `decline`) and more suppliers may be asked.
 *
 * **Awarding** chooses one supplier per line (or none: that line is not ordered now) from the valid quotations of RfqComparison; a choice that is not the lowest
 * valid price needs a reason. It makes **one purchase order per chosen supplier through PurchaseOrderService** (its rates, the line's requisition link, an expected
 * date from the longest quoted lead time) — so every rule of an order still applies and a requisition line is never ordered beyond what is open — and writes the
 * decision on the lines, all in one transaction under the request's row lock (two people awarding the same request: the second is told it is done).
 *
 * Input: ['location_id', 'reply_by', 'needed_by', 'terms', 'remarks', 'purchase_requisition_id', 'items' => [['item_id', 'unit_id', 'quantity', 'notes', 'requisition_item_id'], …],
 *         'suppliers' => [ledger id, …]]
 */
final class RfqService
{
    public const MAX_LINES = 60;

    public function __construct(
        private readonly TenantContext $tenant,
        private readonly NumberSeriesService $numbers,
        private readonly LedgerLookup $ledgers,
        private readonly ItemLookup $items,
        private readonly UomConverter $units,
        private readonly RequisitionFigures $requisitions,
        private readonly RfqComparison $comparison,
        private readonly PurchaseOrderService $orders,
    ) {}

    /**
     * @param  array<string, mixed>  $input
     *
     * @throws ValidationException
     */
    public function create(array $input, User $actor): Rfq
    {
        $data = $this->validated($input, $actor);

        return DB::transaction(function () use ($data, $actor) {
            $number = $this->numbers->next(DocumentType::Rfq, $data['location_id'], now()->startOfDay());   // the number first: requests queue on the series

            $rfq = new Rfq;
            $rfq->forceFill([
                'company_id' => (int) $this->tenant->activeCompanyId(), 'location_id' => $data['location_id'], 'rfq_number' => $number, 'rfq_date' => now()->toDateString(),
                'created_by' => $actor->getKey(), 'updated_by' => $actor->getKey(),
            ] + $data['header']);
            $rfq->save();

            $this->writeLines($rfq, $data['lines'], $actor);
            $this->writeSuppliers($rfq, $data['suppliers'], $actor);

            activity('rfqs')->causedBy($actor)->performedOn($rfq)->event('created')->withProperties(['lines' => count($data['lines']), 'suppliers' => count($data['suppliers'])])->log('created');

            return $rfq->refresh();
        }, 3);
    }

    /**
     * @param  array<string, mixed>  $input
     *
     * @throws ValidationException
     * @throws FieldRuleException
     */
    public function update(Rfq $rfq, array $input, User $actor): Rfq
    {
        return DB::transaction(function () use ($rfq, $input, $actor) {
            $fresh = Rfq::query()->lockForUpdate()->findOrFail($rfq->getKey());

            if (! $fresh->isDraft()) {
                throw new FieldRuleException('Only a draft request for quotation can be changed: once sent, the suppliers have it as it was.');
            }

            $data = $this->validated($input, $actor);

            // outright, not soft: the old rows must free their unique keys (line number, item, supplier)
            $fresh->items()->get()->each->forceDelete();
            $fresh->suppliers()->get()->each->forceDelete();
            $fresh->forceFill(['location_id' => $data['location_id'], 'updated_by' => $actor->getKey()] + $data['header'])->save();
            $this->writeLines($fresh, $data['lines'], $actor);
            $this->writeSuppliers($fresh, $data['suppliers'], $actor);

            activity('rfqs')->causedBy($actor)->performedOn($fresh)->event('updated')->withProperties(['lines' => count($data['lines']), 'suppliers' => count($data['suppliers'])])->log('updated');

            return $fresh->refresh();
        }, 3);
    }

    /**
     * Send a draft to its suppliers: from now on its lines and terms are fixed. The request PDF for each supplier is what they are given.
     *
     * @throws FieldRuleException
     */
    public function send(Rfq $rfq, User $actor): Rfq
    {
        return DB::transaction(function () use ($rfq, $actor) {
            $fresh = $this->lock($rfq, $actor);

            if (! $fresh->isDraft()) {
                throw new FieldRuleException('This request has already been sent, ordered or cancelled.');
            }

            if ($fresh->items()->doesntExist()) {
                throw new FieldRuleException('Add at least one item before sending the request.');
            }

            if ($fresh->suppliers()->doesntExist()) {
                throw new FieldRuleException('Choose at least one supplier to ask before sending the request.');
            }

            if ($fresh->reply_by->toDateString() < now()->toDateString()) {
                throw new FieldRuleException('The reply-by date has passed: change it before sending the request.');
            }

            foreach ($fresh->items()->get() as $line) {
                if ($this->items->usable((int) $line->item_id) === null) {
                    throw new FieldRuleException("Line {$line->line_no} ({$line->item_name}) is no longer an approved, active item.");
                }
            }

            foreach ($fresh->suppliers()->get() as $supplier) {
                if ($this->ledgers->usable((int) $supplier->supplier_ledger_id, LedgerType::Supplier) === null) {
                    throw new FieldRuleException("{$supplier->supplier_name} is no longer an approved, active supplier: take it off the request.");
                }
            }

            $fresh->forceFill(['state' => 'sent', 'sent_at' => now(), 'sent_by' => $actor->getKey(), 'updated_by' => $actor->getKey()])->save();

            activity('rfqs')->causedBy($actor)->performedOn($fresh)->event('sent')->withProperties(['suppliers' => $fresh->suppliers()->count()])->log('sent');

            return $fresh->refresh();
        }, 3);
    }

    /**
     * Ask one more supplier — on a draft, or one already with the suppliers (a late addition gets the same request).
     *
     * @throws ValidationException
     * @throws FieldRuleException
     */
    public function addSupplier(Rfq $rfq, int $ledgerId, User $actor): RfqSupplier
    {
        return DB::transaction(function () use ($rfq, $ledgerId, $actor) {
            $fresh = $this->lock($rfq, $actor);

            if (! $fresh->isOpen()) {
                throw new FieldRuleException('This request has been ordered or cancelled: no more suppliers can be asked.');
            }

            $supplier = $this->ledgers->usable($ledgerId, LedgerType::Supplier);

            if ($supplier === null) {
                throw ValidationException::withMessages(['supplier' => 'Choose an approved, active supplier.']);
            }

            if ($fresh->suppliers()->where('supplier_ledger_id', $supplier->getKey())->exists()) {
                throw ValidationException::withMessages(['supplier' => "{$supplier->name} has already been asked."]);
            }

            if ($fresh->suppliers()->count() >= Rfq::MAX_SUPPLIERS) {
                throw ValidationException::withMessages(['supplier' => 'A request can go to at most '.Rfq::MAX_SUPPLIERS.' suppliers.']);
            }

            $row = $this->writeSuppliers($fresh, [['id' => (int) $supplier->getKey(), 'name' => $supplier->name]], $actor)[0];

            activity('rfqs')->causedBy($actor)->performedOn($fresh)->event('supplier_added')->withProperties(['supplier' => $supplier->name])->log('supplier_added');

            return $row;
        }, 3);
    }

    /**
     * Record (or record again) what a supplier quoted. Input: ['quote_reference', 'quote_date' (today), 'valid_until', 'payment_terms', 'remarks',
     * 'lines' => [rfq line id => ['rate', 'lead_time_days', 'remarks']]]. A line left without a rate was not quoted. Recording again replaces the supplier's prices
     * (the audit log keeps both).
     *
     * @param  array<string, mixed>  $input
     *
     * @throws ValidationException
     * @throws FieldRuleException
     */
    public function recordQuote(Rfq $rfq, int $rfqSupplierId, array $input, User $actor): RfqSupplier
    {
        return DB::transaction(function () use ($rfq, $rfqSupplierId, $input, $actor) {
            $fresh = $this->lock($rfq, $actor);

            if (! $fresh->isSent()) {
                throw new FieldRuleException($fresh->isDraft() ? 'Send the request before recording quotations.' : 'This request has been ordered or cancelled: its quotations no longer change.');
            }

            $supplier = RfqSupplier::query()->where('rfq_id', $fresh->getKey())->whereKey($rfqSupplierId)->firstOrFail();
            $errors = [];
            $today = now()->toDateString();

            $reference = trim((string) ($input['quote_reference'] ?? ''));
            $quoteDate = (string) ($input['quote_date'] ?? '') === '' ? $today : (string) $input['quote_date'];
            $validUntil = trim((string) ($input['valid_until'] ?? ''));
            $terms = trim((string) preg_replace('/\s+/u', ' ', (string) ($input['payment_terms'] ?? '')));
            $remarks = trim((string) ($input['remarks'] ?? ''));

            if (mb_strlen($reference) > 60) {
                $errors['quote_reference'] = 'The supplier’s reference can be at most 60 characters.';
            }

            if (! $this->isDate($quoteDate)) {
                $errors['quote_date'] = 'Enter the date of the supplier’s quotation.';
            } elseif ($quoteDate > $today) {
                $errors['quote_date'] = 'The quotation date cannot be in the future.';
            } elseif ($quoteDate < $fresh->rfq_date->toDateString()) {
                $errors['quote_date'] = 'The quotation cannot be dated before the request was made.';
            }

            if ($validUntil !== '' && ! $this->isDate($validUntil)) {
                $errors['valid_until'] = 'Enter a valid date, or leave it blank.';
            } elseif ($validUntil !== '' && ! isset($errors['quote_date']) && $validUntil < $quoteDate) {
                $errors['valid_until'] = 'A quotation cannot run out before it was made.';
            }

            if (mb_strlen($terms) > 300) {
                $errors['payment_terms'] = 'Payment terms can be at most 300 characters.';
            }

            if (mb_strlen($remarks) > 500) {
                $errors['remarks'] = 'Remarks can be at most 500 characters.';
            }

            $lineIds = $fresh->items()->pluck('id')->map(fn ($id) => (int) $id)->all();
            $given = (array) ($input['lines'] ?? []);
            $prices = [];

            foreach ($given as $lineId => $row) {
                $row = (array) $row;

                if (! in_array((int) $lineId, $lineIds, true)) {
                    $errors['lines'] = 'A price was given for a line that is not on this request.';

                    continue;
                }

                $rate = trim((string) ($row['rate'] ?? ''));
                $lead = trim((string) ($row['lead_time_days'] ?? ''));
                $note = trim((string) ($row['remarks'] ?? ''));

                if ($rate === '') {
                    continue;   // not quoted
                }

                if (preg_match('/^\d{1,11}(\.\d{1,4})?$/', $rate) !== 1 || bccomp($rate, '0', 4) <= 0) {
                    $errors["lines.$lineId.rate"] = 'Enter the price per unit (more than zero, up to 4 decimals), or leave it blank if it was not quoted.';
                }

                if ($lead !== '' && (! ctype_digit($lead) || (int) $lead > 365)) {
                    $errors["lines.$lineId.lead_time_days"] = 'Enter the lead time in days (0 to 365), or leave it blank.';
                }

                if (mb_strlen($note) > 300) {
                    $errors["lines.$lineId.remarks"] = 'A note can be at most 300 characters.';
                }

                $prices[(int) $lineId] = ['rate' => $rate, 'lead_time_days' => $lead === '' ? null : (int) $lead, 'remarks' => $note === '' ? null : $note];
            }

            if ($prices === [] && ! isset($errors['lines'])) {
                $errors['lines'] = 'Enter the price of at least one line. If the supplier will not quote, record that it declined.';
            }

            if ($errors !== []) {
                throw ValidationException::withMessages($errors);
            }

            $before = $supplier->quoteLines()->get()->mapWithKeys(fn (RfqQuoteLine $l) => [(int) $l->rfq_item_id => (string) $l->rate])->all();
            $supplier->quoteLines()->get()->each->forceDelete();

            foreach ($prices as $lineId => $p) {
                $line = new RfqQuoteLine;
                $line->forceFill([
                    'company_id' => (int) $fresh->company_id, 'rfq_supplier_id' => $supplier->getKey(), 'rfq_item_id' => $lineId, 'rate' => bcadd($p['rate'], '0', 4),
                    'lead_time_days' => $p['lead_time_days'], 'remarks' => $p['remarks'], 'created_by' => $actor->getKey(), 'updated_by' => $actor->getKey(),
                ])->save();
            }

            $supplier->forceFill([
                'state' => 'quoted', 'quote_reference' => $reference === '' ? null : $reference, 'quote_date' => $quoteDate, 'valid_until' => $validUntil === '' ? null : $validUntil,
                'payment_terms' => $terms === '' ? null : $terms, 'remarks' => $remarks === '' ? null : $remarks, 'decline_reason' => null,
                'recorded_at' => now(), 'recorded_by' => $actor->getKey(), 'updated_by' => $actor->getKey(),
            ])->save();

            activity('rfqs')->causedBy($actor)->performedOn($fresh)->event($before === [] ? 'quote_recorded' : 'quote_changed')->withProperties([
                'supplier' => $supplier->supplier_name, 'before' => $before, 'after' => array_map(fn (array $p) => bcadd($p['rate'], '0', 4), $prices),
            ])->log($before === [] ? 'quote_recorded' : 'quote_changed');

            return $supplier->refresh();
        }, 3);
    }

    /**
     * The supplier will not quote (or withdrew its quotation). Its prices, if any, are taken off the comparison.
     *
     * @throws ValidationException
     * @throws FieldRuleException
     */
    public function decline(Rfq $rfq, int $rfqSupplierId, string $reason, User $actor): RfqSupplier
    {
        $reason = trim((string) preg_replace('/\s+/u', ' ', $reason));

        if (mb_strlen($reason) < 3 || mb_strlen($reason) > 300) {
            throw ValidationException::withMessages(['reason' => 'Say why the supplier did not quote (3 to 300 characters).']);
        }

        return DB::transaction(function () use ($rfq, $rfqSupplierId, $reason, $actor) {
            $fresh = $this->lock($rfq, $actor);

            if (! $fresh->isSent()) {
                throw new FieldRuleException('Only a request that is with the suppliers takes their answers.');
            }

            $supplier = RfqSupplier::query()->where('rfq_id', $fresh->getKey())->whereKey($rfqSupplierId)->firstOrFail();
            $supplier->quoteLines()->get()->each->forceDelete();
            $supplier->forceFill(['state' => 'declined', 'decline_reason' => $reason, 'recorded_at' => now(), 'recorded_by' => $actor->getKey(), 'updated_by' => $actor->getKey()])->save();

            activity('rfqs')->causedBy($actor)->performedOn($fresh)->event('supplier_declined')->withProperties(['supplier' => $supplier->supplier_name, 'reason' => $reason])->log('supplier_declined');

            return $supplier->refresh();
        }, 3);
    }

    /**
     * Choose a supplier per line and make the purchase orders. `$choices`: rfq line id => rfq supplier id ('' = not now); `$reasons`: rfq line id => why the choice
     * is not the lowest valid price. Returns the orders made (drafts, to be sent for approval as usual).
     *
     * @param  array<int|string, mixed>  $choices
     * @param  array<int|string, mixed>  $reasons
     * @return list<PurchaseOrder>
     *
     * @throws ValidationException
     * @throws FieldRuleException
     */
    public function award(Rfq $rfq, array $choices, array $reasons, User $actor): array
    {
        return DB::transaction(function () use ($rfq, $choices, $reasons, $actor) {
            $fresh = $this->lock($rfq, $actor);   // two people awarding the same request queue here; the second sees it awarded

            if (! $fresh->isSent()) {
                throw new FieldRuleException($fresh->isAwarded() ? 'This request has already been ordered.' : ($fresh->isDraft() ? 'Send the request and record the quotations first.' : 'This request has been cancelled.'));
            }

            if (Gate::forUser($actor)->denies('award', $fresh)) {
                throw new FieldRuleException('You cannot choose suppliers and make purchase orders.');
            }

            $comparison = $this->comparison->compare($fresh, withContext: false);
            $errors = [];
            $picks = [];

            foreach ($comparison['lines'] as $lineId => $line) {
                $choice = trim((string) ($choices[$lineId] ?? ''));

                if ($choice === '') {
                    continue;   // not ordered now
                }

                $quote = ctype_digit($choice) ? ($line['quotes'][(int) $choice] ?? null) : null;

                if ($quote === null) {
                    $errors["choices.$lineId"] = 'Choose a supplier that quoted for this line.';

                    continue;
                }

                if (! $quote['valid']) {
                    $errors["choices.$lineId"] = "The quotation from {$comparison['suppliers'][(int) $choice]['name']} has run out: record a new one before choosing it.";

                    continue;
                }

                $reason = trim((string) preg_replace('/\s+/u', ' ', (string) ($reasons[$lineId] ?? '')));

                if (! $quote['lowest'] && (mb_strlen($reason) < 10 || mb_strlen($reason) > 500)) {
                    $lowest = $comparison['suppliers'][$line['lowest_suppliers'][0]]['name'];
                    $errors["reasons.$lineId"] = "This is not the lowest valid price (₹ {$this->trim($line['lowest_rate'] ?? '0')} from {$lowest}): say why it is chosen (10 to 500 characters).";

                    continue;
                }

                if (mb_strlen($reason) > 500) {
                    $errors["reasons.$lineId"] = 'A reason can be at most 500 characters.';

                    continue;
                }

                $picks[(int) $choice][] = ['line' => $lineId, 'rate' => $quote['rate'], 'lowest' => $line['lowest_rate'], 'reason' => $reason === '' ? null : $reason, 'lead' => $quote['lead_time_days']];
            }

            if ($errors === [] && $picks === []) {
                $errors['choices'] = 'Choose a supplier for at least one line.';
            }

            if ($errors !== []) {
                throw ValidationException::withMessages($errors);
            }

            $lines = RfqItem::query()->where('rfq_id', $fresh->getKey())->get()->keyBy('id');
            $suppliers = RfqSupplier::query()->where('rfq_id', $fresh->getKey())->get()->keyBy('id');
            $orders = [];
            ksort($picks);   // the order suppliers were asked in: the purchase orders are numbered that way

            foreach ($picks as $supplierId => $chosen) {
                $supplier = $suppliers[$supplierId];
                $leads = array_values(array_filter(array_column($chosen, 'lead'), fn ($v) => $v !== null));
                $quoted = 'As quoted'.($supplier->quote_reference ? ' in '.$supplier->quote_reference : '').($supplier->quote_date ? ' of '.$supplier->quote_date->format('d-m-Y') : '').'.';

                try {
                    $order = $this->orders->create([
                        'location_id' => $fresh->location_id, 'supplier_ledger_id' => $supplier->supplier_ledger_id,
                        'expected_date' => $leads === [] ? '' : now()->addDays(max($leads))->toDateString(),
                        'terms' => mb_substr(implode("\n", array_filter([$quoted, $supplier->payment_terms ? 'Payment: '.$supplier->payment_terms : null, $fresh->terms])), 0, 2000),
                        'remarks' => "From request for quotation {$fresh->rfq_number}.",
                        'items' => array_map(fn (array $c) => [
                            'item_id' => $lines[$c['line']]->item_id, 'unit_id' => $lines[$c['line']]->unit_id, 'quantity' => (string) $lines[$c['line']]->quantity, 'rate' => $c['rate'],
                            'requisition_item_id' => (string) ($lines[$c['line']]->purchase_requisition_item_id ?? ''),
                        ], $chosen),
                    ], $actor);
                } catch (ValidationException $e) {
                    throw ValidationException::withMessages(['award' => "{$supplier->supplier_name}: ".collect($e->errors())->flatten()->first()]);
                } catch (FieldRuleException $e) {
                    throw ValidationException::withMessages(['award' => "{$supplier->supplier_name}: {$e->getMessage()}"]);
                }

                $supplier->forceFill(['purchase_order_id' => $order->getKey(), 'updated_by' => $actor->getKey()])->save();

                foreach ($chosen as $c) {
                    $lines[$c['line']]->forceFill([
                        'awarded_rfq_supplier_id' => $supplierId, 'awarded_rate' => $c['rate'], 'lowest_rate' => $c['lowest'], 'award_reason' => $c['reason'], 'updated_by' => $actor->getKey(),
                    ])->save();
                }

                $orders[] = $order;
            }

            $fresh->forceFill(['state' => 'awarded', 'awarded_at' => now(), 'awarded_by' => $actor->getKey(), 'updated_by' => $actor->getKey()])->save();

            activity('rfqs')->causedBy($actor)->performedOn($fresh)->event('awarded')->withProperties([
                'orders' => array_map(fn (PurchaseOrder $o) => $o->po_number, $orders),
                'not_lowest' => collect($picks)->flatten(1)->filter(fn (array $c) => $c['lowest'] !== null && bccomp($c['rate'], $c['lowest'], 4) > 0)->count(),
            ])->log('awarded');

            return $orders;
        }, 3);
    }

    /**
     * @throws ValidationException
     * @throws FieldRuleException
     */
    public function cancel(Rfq $rfq, string $reason, User $actor): Rfq
    {
        $reason = trim((string) preg_replace('/\s+/u', ' ', $reason));

        if (mb_strlen($reason) < 3 || mb_strlen($reason) > 500) {
            throw ValidationException::withMessages(['reason' => 'Say why the request is being cancelled (3 to 500 characters).']);
        }

        return DB::transaction(function () use ($rfq, $reason, $actor) {
            $fresh = $this->lock($rfq, $actor);

            if (! $fresh->isOpen()) {
                throw new FieldRuleException('This request has already been ordered or cancelled.');
            }

            $fresh->forceFill(['state' => 'cancelled', 'cancelled_at' => now(), 'cancel_reason' => $reason, 'updated_by' => $actor->getKey()])->save();

            activity('rfqs')->causedBy($actor)->performedOn($fresh)->event('cancelled')->withProperties(['reason' => $reason])->log('cancelled');

            return $fresh->refresh();
        }, 3);
    }

    /**
     * What a request made from a requisition starts with: the requisition's branch and needed-by date, and its lines that are **still open**, each in the line's own
     * unit when what is left is a whole number of it (else the item's base unit), linked to the requisition line. Only an approved, open requisition the person can see.
     *
     * @return array{location_id: int, needed_by: string, rows: list<array{item_id: string, item_label: string, unit_id: string, quantity: string, requisition_item_id: string, notes: string}>}|null
     */
    public function fromRequisition(int $requisitionId, User $actor): ?array
    {
        $requisition = PurchaseRequisition::query()->find($requisitionId);

        if ($requisition === null || ! $requisition->isOrderable() || Gate::forUser($actor)->denies('view', $requisition)) {
            return null;
        }

        $rows = [];

        foreach ($this->requisitions->openLines((int) $requisition->company_id, [(int) $requisition->location_id]) as $line) {
            if ($line['requisition_id'] !== (int) $requisition->id || ($item = $this->items->usable($line['item_id'])) === null) {
                continue;
            }

            $unit = $this->unitOf($item, $line['unit_id']);
            $quantity = $line['open'];
            $unitId = (int) $item->base_unit_id;

            if ($unit !== null) {
                try {
                    $quantity = $this->units->fromBase($item, $line['open'], $unit);
                    $unitId = (int) $unit->getKey();
                } catch (UomException) {
                    // what is left is not a whole number of that unit: ask for it in the base unit
                }
            }

            $rows[] = [
                'item_id' => (string) $item->id, 'item_label' => trim($item->code.' · '.$item->name), 'unit_id' => (string) $unitId,
                'quantity' => $this->trim($quantity), 'requisition_item_id' => (string) $line['id'], 'notes' => '',
            ];
        }

        return ['location_id' => (int) $requisition->location_id, 'needed_by' => $requisition->needed_by->toDateString(), 'rows' => $rows];
    }

    // ---- internals ------------------------------------------------------------------------------------------------

    /**
     * @param  array<string, mixed>  $input
     * @return array{location_id: int, header: array<string, mixed>, lines: list<array<string, mixed>>, suppliers: list<array{id: int, name: string}>}
     *
     * @throws ValidationException
     */
    private function validated(array $input, User $actor): array
    {
        $errors = [];
        $companyId = (int) $this->tenant->activeCompanyId();
        $today = now()->toDateString();

        $locationId = is_numeric($input['location_id'] ?? null) ? (int) $input['location_id'] : 0;
        $reach = $this->tenant->accessibleLocationIdsFor($actor, $companyId);

        if (Location::query()->whereKey($locationId)->where('status', 'active')->doesntExist() || ($reach !== null && ! in_array($locationId, $reach, true))) {
            $errors['location_id'] = 'Choose a branch you work in.';
        }

        $replyBy = (string) ($input['reply_by'] ?? '');
        $neededBy = trim((string) ($input['needed_by'] ?? ''));

        if (! $this->isDate($replyBy)) {
            $errors['reply_by'] = 'Say by when the suppliers should answer.';
        } elseif ($replyBy < $today) {
            $errors['reply_by'] = 'The reply-by date cannot be in the past.';
        }

        if ($neededBy !== '' && ! $this->isDate($neededBy)) {
            $errors['needed_by'] = 'Enter a valid date, or leave it blank.';
        } elseif ($neededBy !== '' && $neededBy < $today) {
            $errors['needed_by'] = 'The goods cannot be needed in the past.';
        }

        $terms = trim((string) ($input['terms'] ?? ''));
        $remarks = trim((string) ($input['remarks'] ?? ''));

        if (mb_strlen($terms) > 2000) {
            $errors['terms'] = 'Terms can be at most 2000 characters.';
        }

        if (mb_strlen($remarks) > 1000) {
            $errors['remarks'] = 'Remarks can be at most 1000 characters.';
        }

        // the requisition it was made from (optional): approved, open, at this branch
        $requisitionId = null;
        $raw = trim((string) ($input['purchase_requisition_id'] ?? ''));

        if ($raw !== '') {
            $requisition = ctype_digit($raw) ? PurchaseRequisition::query()->find((int) $raw) : null;

            if ($requisition === null || ! $requisition->isOrderable() || (int) $requisition->location_id !== $locationId || ! $actor->can('purchase_requisition.view')) {
                $errors['purchase_requisition_id'] = 'The requisition must be approved, open, at this branch and one you can see.';
            } else {
                $requisitionId = (int) $requisition->getKey();
            }
        }

        // lines
        $rows = array_values((array) ($input['items'] ?? []));
        $lines = [];
        $seen = [];

        if ($rows === []) {
            $errors['items'] = 'Add at least one item.';
        } elseif (count($rows) > self::MAX_LINES) {
            $errors['items'] = 'A request can have at most '.self::MAX_LINES.' lines.';
        }

        foreach (array_slice($rows, 0, self::MAX_LINES) as $i => $row) {
            $row = (array) $row;
            $key = "items.$i";
            $item = is_numeric($row['item_id'] ?? null) ? $this->items->usable((int) $row['item_id']) : null;

            if ($item === null) {
                $errors["$key.item_id"] = 'Choose an approved, active item.';

                continue;
            }

            if (isset($seen[$item->getKey()])) {
                $errors["$key.item_id"] = 'This item is already on line '.$seen[$item->getKey()].': ask for each item once.';

                continue;
            }

            $seen[$item->getKey()] = $i + 1;
            $unit = is_numeric($row['unit_id'] ?? null) ? $this->unitOf($item, (int) $row['unit_id']) : null;

            if ($unit === null) {
                $errors["$key.unit_id"] = 'Choose one of the units this item has.';

                continue;
            }

            $quantity = trim((string) ($row['quantity'] ?? ''));
            $notes = trim((string) ($row['notes'] ?? ''));
            $link = trim((string) ($row['requisition_item_id'] ?? ''));

            if (preg_match('/^\d{1,12}(\.\d{1,3})?$/', $quantity) !== 1 || bccomp($quantity, '0', 3) <= 0) {
                $errors["$key.quantity"] = 'Enter a quantity greater than zero, with up to 3 decimals.';
            } elseif (! $this->units->accepts($unit, $quantity)) {
                $errors["$key.quantity"] = "{$unit->name} cannot be split: enter a whole number.";
            }

            if (mb_strlen($notes) > 300) {
                $errors["$key.notes"] = 'A note can be at most 300 characters.';
            }

            if (isset($errors["$key.quantity"]) || isset($errors["$key.notes"])) {
                continue;
            }

            $quantity = bcadd($quantity, '0', 3);
            $base = $this->units->toBase($item, $quantity, $unit);
            $linkId = ctype_digit($link) && (int) $link > 0 ? (int) $link : null;

            if ($linkId !== null && ($problem = $this->linkProblem($linkId, (int) $item->getKey(), $locationId, $base, $companyId, $actor)) !== null) {
                $errors["$key.requisition_item_id"] = $problem;

                continue;
            }

            $lines[] = [
                'item_id' => $item->getKey(), 'unit_id' => $unit->getKey(), 'item_name' => $item->name, 'quantity' => $quantity, 'base_quantity' => $base,
                'purchase_requisition_item_id' => $linkId, 'notes' => $notes === '' ? null : $notes,
            ];
        }

        // suppliers (optional while a draft; needed to send)
        $supplierIds = array_values(array_unique(array_map('intval', array_filter((array) ($input['suppliers'] ?? []), 'is_numeric'))));
        $suppliers = [];

        if (count($supplierIds) > Rfq::MAX_SUPPLIERS) {
            $errors['suppliers'] = 'A request can go to at most '.Rfq::MAX_SUPPLIERS.' suppliers.';
        }

        foreach (array_slice($supplierIds, 0, Rfq::MAX_SUPPLIERS) as $id) {
            $ledger = $this->ledgers->usable($id, LedgerType::Supplier);

            if ($ledger === null) {
                $errors['suppliers'] = 'Every supplier must be an approved, active supplier.';

                continue;
            }

            $suppliers[] = ['id' => (int) $ledger->getKey(), 'name' => $ledger->name];
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return [
            'location_id' => $locationId,
            'header' => [
                'reply_by' => $replyBy, 'needed_by' => $neededBy === '' ? null : $neededBy, 'purchase_requisition_id' => $requisitionId,
                'terms' => $terms === '' ? null : $terms, 'remarks' => $remarks === '' ? null : $remarks,
            ],
            'lines' => $lines,
            'suppliers' => $suppliers,
        ];
    }

    /** Why a line may not stand for that requisition line, or null: approved, open, same company, branch and item, and asking no more than is still open. */
    private function linkProblem(int $linkId, int $itemId, int $locationId, string $baseQuantity, int $companyId, User $actor): ?string
    {
        if (! $actor->can('purchase_requisition.view')) {
            return 'You cannot see requisitions, so a line cannot stand for one.';
        }

        $ri = DB::table('purchase_requisition_items as ri')->join('purchase_requisitions as r', 'r.id', '=', 'ri.purchase_requisition_id')
            ->where('r.company_id', $companyId)->where('ri.id', $linkId)->whereNull('ri.deleted_at')->whereNull('r.deleted_at')
            ->first(['ri.item_id', 'ri.base_quantity', 'r.requisition_number', 'r.location_id', 'r.approval_status', 'r.state']);

        if ($ri === null) {
            return 'That requisition line does not exist.';
        }

        if ($ri->approval_status !== 'approved' || $ri->state !== 'open') {
            return "Requisition {$ri->requisition_number} is not approved and open.";
        }

        if ((int) $ri->location_id !== $locationId) {
            return "Requisition {$ri->requisition_number} is for another branch.";
        }

        if ((int) $ri->item_id !== $itemId) {
            return "This is not the item requisition {$ri->requisition_number} asked for.";
        }

        $held = $this->requisitions->onOrders([$linkId]);
        $open = RequisitionFigures::openOf((string) $ri->base_quantity, bcadd($held[$linkId]['approved'] ?? '0', $held[$linkId]['waiting'] ?? '0', 3));

        if (bccomp($baseQuantity, $open, 3) > 0) {
            return "Only {$this->trim($open)} (in the item’s base unit) of this requisition line is still open.";
        }

        return null;
    }

    /** @throws FieldRuleException */
    private function lock(Rfq $rfq, User $actor): Rfq
    {
        $fresh = Rfq::query()->lockForUpdate()->findOrFail($rfq->getKey());
        $reach = $this->tenant->accessibleLocationIdsFor($actor, (int) $fresh->company_id);

        if ($reach !== null && ! in_array((int) $fresh->location_id, $reach, true)) {
            throw new FieldRuleException('This is in a branch you do not work in.');
        }

        return $fresh;
    }

    private function isDate(string $value): bool
    {
        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        return $parsed !== false && $parsed->format('Y-m-d') === $value;
    }

    private function unitOf(Item $item, int $unitId): ?Unit
    {
        if ($unitId === (int) $item->base_unit_id) {
            return $item->baseUnit;
        }

        return $item->uoms->firstWhere('unit_id', $unitId)?->unit;
    }

    /** @param  list<array<string, mixed>>  $lines */
    private function writeLines(Rfq $rfq, array $lines, User $actor): void
    {
        foreach ($lines as $i => $l) {
            $line = new RfqItem;
            $line->forceFill([
                'company_id' => (int) $rfq->company_id, 'rfq_id' => $rfq->getKey(), 'line_no' => $i + 1, 'created_by' => $actor->getKey(), 'updated_by' => $actor->getKey(),
            ] + $l)->save();
        }
    }

    /**
     * @param  list<array{id: int, name: string}>  $suppliers
     * @return list<RfqSupplier>
     */
    private function writeSuppliers(Rfq $rfq, array $suppliers, User $actor): array
    {
        $rows = [];

        foreach ($suppliers as $s) {
            $row = new RfqSupplier;
            $row->forceFill([
                'company_id' => (int) $rfq->company_id, 'rfq_id' => $rfq->getKey(), 'supplier_ledger_id' => $s['id'], 'supplier_name' => $s['name'],
                'created_by' => $actor->getKey(), 'updated_by' => $actor->getKey(),
            ])->save();
            $rows[] = $row;
        }

        return $rows;
    }

    private function trim(string $quantity): string
    {
        return rtrim(rtrim($quantity, '0'), '.') ?: '0';
    }
}

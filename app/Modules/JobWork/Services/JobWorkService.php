<?php

namespace App\Modules\JobWork\Services;

use App\Models\User;
use App\Modules\CRM\Exceptions\FieldRuleException;
use App\Modules\Inventory\Exceptions\StockException;
use App\Modules\Inventory\Models\Batch;
use App\Modules\Inventory\Services\BatchMaker;
use App\Modules\Inventory\Services\StockService;
use App\Modules\JobWork\Models\JobWorkEntry;
use App\Modules\JobWork\Models\JobWorkEntryLine;
use App\Modules\JobWork\Models\JobWorkLine;
use App\Modules\JobWork\Models\JobWorkOrder;
use App\Modules\Masters\Enums\LedgerType;
use App\Modules\Masters\Models\Item;
use App\Modules\Masters\Services\ItemLookup;
use App\Modules\Masters\Services\LedgerLookup;
use App\Modules\Shared\Enums\DocumentType;
use App\Modules\Shared\Models\Location;
use App\Modules\Shared\Services\NumberSeriesService;
use App\Modules\Shared\Tenancy\TenantContext;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Job work orders — the one door for their data and for everything that moves stock because of them.
 *
 *  - **Making one** (draft): a branch the person works in, an approved, active **supplier** (the job worker), the process, the **processed item** expected back and how many, the job charge per
 *    unit, and the items to send with their quantities. Each input's `per_output` (planned ÷ expected) is fixed then. The number is taken first, in the transaction.
 *  - **Sending** takes material out of stock at the order's branch (`StockService::issue`) on a numbered delivery challan, up to the planned quantity plus the company's tolerance.
 *    The first dispatch moves the order to *sent* (with the job worker).
 *  - **Receiving** puts the good processed units into stock at the material they consumed plus the job charge; rejects consume material and go nowhere; material that comes back unused goes
 *    back into stock at its sending cost; material the job worker lost is written off. The processed units may not exceed what the material that is out can make (plus the tolerance).
 *  - **Completing** needs every item accounted for (nothing left with the job worker) — or, with a note, writes the rest off. **Cancelling** is only before anything was sent.
 *  - Every dispatch and receipt carries an `entry_key` made when the form opened: a double click or a retried request is one entry. The order row is locked first for every change.
 *
 * What was sent, consumed and is still out is never stored: `JobWorkFigures` works it out.
 */
final class JobWorkService
{
    public const MAX_LINES = 20;

    public function __construct(
        private readonly TenantContext $tenant,
        private readonly NumberSeriesService $numbers,
        private readonly ItemLookup $items,
        private readonly LedgerLookup $ledgers,
        private readonly StockService $stock,
        private readonly BatchMaker $batches,
        private readonly JobWorkFigures $figures,
    ) {}

    /**
     * @param  array<string, mixed>  $input  location_id, supplier_ledger_id, process, output_item_id, expected_quantity, rate, order_date, expected_date, remarks, lines => [[item_id, planned_quantity], …]
     *
     * @throws ValidationException
     */
    public function create(array $input, User $actor): JobWorkOrder
    {
        $data = $this->validated($input, $actor);

        return DB::transaction(function () use ($data, $actor) {
            $number = $this->numbers->next(DocumentType::JobWork, $data['location_id'], now()->startOfDay());

            $order = new JobWorkOrder;
            $order->forceFill([
                'company_id' => (int) $this->tenant->activeCompanyId(), 'location_id' => $data['location_id'], 'order_number' => $number,
                'created_by' => $actor->getKey(), 'updated_by' => $actor->getKey(),
            ] + $data['header'])->save();
            $this->writeLines($order, $data['lines'], $data['header']['expected_quantity']);

            activity('job_work')->causedBy($actor)->performedOn($order)->event('created')->log('created');

            return $order->refresh();
        }, 3);
    }

    /**
     * @param  array<string, mixed>  $input
     *
     * @throws ValidationException
     * @throws FieldRuleException
     */
    public function update(JobWorkOrder $order, array $input, User $actor): JobWorkOrder
    {
        return DB::transaction(function () use ($order, $input, $actor) {
            $fresh = $this->lock($order);

            if ($fresh->state !== 'draft') {
                throw new FieldRuleException('Only a draft job work order can be changed: material has already been sent on this one.');
            }

            $data = $this->validated($input, $actor);

            $fresh->lines()->get()->each->forceDelete();   // outright: the old lines must free their unique keys
            $fresh->forceFill(['location_id' => $data['location_id'], 'updated_by' => $actor->getKey()] + $data['header'])->save();
            $this->writeLines($fresh, $data['lines'], $data['header']['expected_quantity']);

            activity('job_work')->causedBy($actor)->performedOn($fresh)->event('updated')->log('updated');

            return $fresh->refresh();
        }, 3);
    }

    /**
     * Send material on a delivery challan.
     *
     * @param  array<int|string, array<string, mixed>>  $lines  job work line id => [quantity, batch_id]
     *
     * @throws ValidationException
     * @throws FieldRuleException
     * @throws StockException
     */
    public function dispatch(JobWorkOrder $order, array $lines, string $entryKey, User $actor): JobWorkEntry
    {
        $entryKey = $this->key($entryKey);

        return DB::transaction(function () use ($order, $lines, $entryKey, $actor) {
            $fresh = $this->lock($order);
            $this->assertBranch($fresh, $actor);

            if (($again = JobWorkEntry::query()->where('job_work_order_id', $fresh->id)->where('entry_key', $entryKey)->first()) !== null) {
                return $again;
            }

            if (! $fresh->canSend()) {
                throw new FieldRuleException('Material can be sent only on an order that is not finished.');
            }

            if ($this->ledgers->usable((int) $fresh->supplier_ledger_id, LedgerType::Supplier) === null) {
                throw new FieldRuleException('The job worker is no longer an approved, active supplier.');
            }

            $figures = collect($this->figures->forOrder($fresh)['lines'])->keyBy('id');
            $plan = [];
            $errors = [];

            foreach ($fresh->lines()->get() as $line) {
                $row = (array) ($lines[$line->id] ?? []);
                $quantity = trim((string) ($row['quantity'] ?? ''));

                if ($quantity === '' || (preg_match('/^\d{1,12}(\.\d{1,3})?$/', $quantity) === 1 && bccomp($quantity, '0', 3) === 0)) {
                    continue;
                }

                if (preg_match('/^\d{1,12}(\.\d{1,3})?$/', $quantity) !== 1) {
                    $errors["lines.{$line->id}.quantity"] = 'Enter a quantity (a number, up to 3 decimals).';

                    continue;
                }

                $may = (string) $figures[$line->id]['may_send'];

                if (bccomp($quantity, $may, 3) > 0) {
                    $errors["lines.{$line->id}.quantity"] = bccomp($may, '0', 3) === 0
                        ? "All of {$line->item_name} the order allows has been sent."
                        : 'You can send at most '.$this->plain($may)." more of {$line->item_name} (the planned quantity plus the tolerance).";

                    continue;
                }

                $item = $this->items->usable((int) $line->item_id);

                if ($item === null) {
                    $errors["lines.{$line->id}.quantity"] = "{$line->item_name} is no longer an approved, active item.";

                    continue;
                }

                $batch = $this->batchOf($item, $row['batch_id'] ?? null, "lines.{$line->id}.batch_id", $errors);
                $plan[] = ['line' => $line, 'item' => $item, 'batch' => $batch, 'quantity' => bcadd($quantity, '0', 3)];
            }

            if ($errors === [] && $plan === []) {
                $errors['lines'] = 'Enter how much of at least one item is being sent.';
            }

            if ($errors !== []) {
                throw ValidationException::withMessages($errors);
            }

            $count = JobWorkEntry::query()->where('job_work_order_id', $fresh->id)->where('kind', 'dispatch')->count();

            $entry = new JobWorkEntry;
            $entry->forceFill([
                'company_id' => $fresh->company_id, 'job_work_order_id' => $fresh->id, 'kind' => 'dispatch', 'challan_no' => $fresh->order_number.'-'.($count + 1),
                'entry_key' => $entryKey, 'recorded_by' => $actor->getKey(), 'recorded_at' => now(),
            ])->save();

            foreach ($plan as $p) {
                // stock first (keyed on the entry and the line, so it posts once), then the record of it with the value the stock ledger says left
                $moved = $this->stock->issue($p['item'], (int) $fresh->location_id, $p['quantity'], $p['batch'], 'job_work_dispatch', (int) $entry->id, (int) $p['line']->id, $actor);
                $this->movement($entry, $p['line'], $p['item'], $p['batch'], 'sent', $p['quantity'], bcadd(ltrim((string) $moved->value, '-'), '0', 2));
            }

            if ($fresh->state === 'draft') {
                $fresh->forceFill(['state' => 'sent', 'sent_at' => now(), 'updated_by' => $actor->getKey()])->save();
            }

            activity('job_work')->causedBy($actor)->performedOn($fresh)->event('sent')->withProperties(['challan' => $entry->challan_no])->log('sent');

            return $entry;
        }, 3);
    }

    /**
     * Record what came back.
     *
     * @param  array<string, mixed>  $input  good_quantity, rejected_quantity, reject_reason, document_no, batch_no, mfg_date, expiry_date,
     *                                       returned => [line id => [quantity, batch_id]], wasted => [line id => quantity]
     *
     * @throws ValidationException
     * @throws FieldRuleException
     * @throws StockException
     */
    public function receive(JobWorkOrder $order, array $input, string $entryKey, User $actor): JobWorkEntry
    {
        $entryKey = $this->key($entryKey);
        $good = $this->optionalQuantity($input['good_quantity'] ?? '', 'good_quantity');
        $rejected = $this->optionalQuantity($input['rejected_quantity'] ?? '', 'rejected_quantity');
        $reason = trim((string) preg_replace('/\s+/u', ' ', (string) ($input['reject_reason'] ?? '')));
        $document = trim((string) ($input['document_no'] ?? ''));

        if (bccomp($rejected, '0', 3) > 0 && (mb_strlen($reason) < 3 || mb_strlen($reason) > 300)) {
            throw ValidationException::withMessages(['reject_reason' => 'Say why they were rejected (3 to 300 characters).']);
        }

        if (mb_strlen($document) > 60) {
            throw ValidationException::withMessages(['document_no' => 'The job worker’s document number can be at most 60 characters.']);
        }

        return DB::transaction(function () use ($order, $input, $good, $rejected, $reason, $document, $entryKey, $actor) {
            $fresh = $this->lock($order);
            $this->assertBranch($fresh, $actor);

            if (($again = JobWorkEntry::query()->where('job_work_order_id', $fresh->id)->where('entry_key', $entryKey)->first()) !== null) {
                return $again;
            }

            if ($fresh->state !== 'sent') {
                throw new FieldRuleException('Goods can be received only on an order whose material is with the job worker.');
            }

            $before = $this->figures->forOrder($fresh);
            $made = bcadd($good, $rejected, 3);

            if (bccomp($made, (string) $before['may_receive'], 3) > 0) {
                throw ValidationException::withMessages(['good_quantity' => bccomp((string) $before['may_receive'], '0', 3) === 0
                    ? 'The material sent cannot make any more processed units: send more material first, or record what was returned or lost.'
                    : 'The material sent can make at most '.$this->plain((string) $before['may_receive']).' more processed units (with the tolerance).']);
            }

            // what this receipt consumes, line by line, and what is then left with the job worker for returns and losses
            $lines = $fresh->lines()->get()->keyBy('id');
            $plan = [];
            $errors = [];
            $materialValue = '0';

            foreach ($before['lines'] as $l) {
                $line = $lines[$l['id']];
                $out = bcsub(bcsub($l['sent'], $l['returned'], 3), $l['wasted'], 3);
                $wanted = bcadd(bcmul(bcadd(bcadd($before['good'], $before['rejected'], 3), $made, 3), (string) $line->per_output, 8), '0.0005', 3);
                $consumedAfter = bccomp($wanted, $out, 3) < 0 ? $wanted : $out;
                $consumedNow = bcsub($consumedAfter, $l['consumed'], 3);
                $left = bcsub($out, $consumedAfter, 3);
                $average = $l['average_cost'] ?? '0';
                $materialValue = bcadd($materialValue, bcmul($consumedNow, $average, 8), 8);

                $returned = $this->optionalQuantity(((array) ($input['returned'][$l['id']] ?? []))['quantity'] ?? '', "returned.{$l['id']}.quantity");
                $wasted = $this->optionalQuantity($input['wasted'][$l['id']] ?? '', "wasted.{$l['id']}");

                if (bccomp(bcadd($returned, $wasted, 3), $left, 3) > 0) {
                    $errors["returned.{$l['id']}.quantity"] = 'Only '.$this->plain($left)." of {$l['item_name']} is still with the job worker after this receipt.";

                    continue;
                }

                $batch = null;

                if (bccomp($returned, '0', 3) > 0) {
                    $item = Item::query()->findOrFail($line->item_id);
                    $batch = $this->batchOf($item, ((array) ($input['returned'][$l['id']] ?? []))['batch_id'] ?? null, "returned.{$l['id']}.batch_id", $errors);

                    if ($batch !== null && ! in_array((int) $batch->id, $l['batches'], true)) {
                        $errors["returned.{$l['id']}.batch_id"] = 'Material comes back into a batch it was sent from.';
                    }
                }

                $plan[] = ['line' => $line, 'returned' => $returned, 'wasted' => $wasted, 'batch' => $batch, 'average' => $average];
            }

            $anyMaterial = collect($plan)->contains(fn (array $p): bool => bccomp($p['returned'], '0', 3) > 0 || bccomp($p['wasted'], '0', 3) > 0);

            if ($errors === [] && bccomp($made, '0', 3) === 0 && ! $anyMaterial) {
                $errors['good_quantity'] = 'Enter what came back: processed units, rejects, material returned unused, or material lost.';
            }

            if ($errors !== []) {
                throw ValidationException::withMessages($errors);
            }

            $output = Item::query()->findOrFail($fresh->output_item_id);
            $charges = bcadd(bcmul($good, (string) $fresh->rate, 6), '0.005', 2);
            $unitCost = bccomp($good, '0', 3) > 0 ? bcadd(bcdiv(bcadd($materialValue, $charges, 8), $good, 8), '0.00005', 4) : '0.0000';
            $batch = bccomp($good, '0', 3) > 0 ? $this->batches->forReceipt($output, $input) : null;

            $entry = new JobWorkEntry;
            $entry->forceFill([
                'company_id' => $fresh->company_id, 'job_work_order_id' => $fresh->id, 'kind' => 'receipt', 'document_no' => $document === '' ? null : $document,
                'good_quantity' => $good, 'rejected_quantity' => $rejected, 'reject_reason' => bccomp($rejected, '0', 3) > 0 ? $reason : null,
                'batch_id' => $batch?->getKey(), 'unit_cost' => $unitCost, 'charge_amount' => $charges,
                'entry_key' => $entryKey, 'recorded_by' => $actor->getKey(), 'recorded_at' => now(),
            ])->save();

            if (bccomp($good, '0', 3) > 0) {
                $this->stock->receive($output, (int) $fresh->location_id, $good, $unitCost, $batch, 'job_work_receipt', (int) $entry->id, 1, $actor);
            }

            foreach ($plan as $p) {
                $item = Item::query()->findOrFail($p['line']->item_id);
                $cost = bcadd((string) $p['average'], '0.00005', 4);

                if (bccomp($p['returned'], '0', 3) > 0) {
                    $moved = $this->stock->receive($item, (int) $fresh->location_id, $p['returned'], $cost, $p['batch'], 'job_work_return', (int) $entry->id, (int) $p['line']->id, $actor);
                    $this->movement($entry, $p['line'], $item, $p['batch'], 'returned', $p['returned'], bcadd(ltrim((string) $moved->value, '-'), '0', 2));
                }

                if (bccomp($p['wasted'], '0', 3) > 0) {
                    $this->movement($entry, $p['line'], $item, null, 'wasted', $p['wasted'], bcadd(bcmul($p['wasted'], (string) $p['average'], 6), '0.005', 2));
                }
            }

            activity('job_work')->causedBy($actor)->performedOn($fresh)->event('received')->withProperties(['good' => $good, 'rejected' => $rejected])->log('received');

            return $entry;
        }, 3);
    }

    /**
     * Close the order. Everything sent must be accounted for (made, returned or lost); with `$writeOffRest` and a note, what is left with the job worker is written off as lost.
     *
     * @throws FieldRuleException
     * @throws ValidationException
     */
    public function complete(JobWorkOrder $order, string $note, bool $writeOffRest, User $actor): JobWorkOrder
    {
        $note = trim((string) preg_replace('/\s+/u', ' ', $note));

        return DB::transaction(function () use ($order, $note, $writeOffRest, $actor) {
            $fresh = $this->lock($order);
            $this->assertBranch($fresh, $actor);

            if ($fresh->state !== 'sent') {
                throw new FieldRuleException('Only an order whose material is with the job worker can be completed.');
            }

            $figures = $this->figures->forOrder($fresh);
            $short = bccomp((string) $figures['good'], (string) $figures['expected'], 3) < 0;

            if (! $figures['accounted'] && ! $writeOffRest) {
                $left = collect($figures['lines'])->filter(fn (array $l): bool => bccomp($l['with_worker'], '0', 3) > 0)
                    ->map(fn (array $l): string => $this->plain($l['with_worker']).' of '.$l['item_name'])->implode(', ');

                throw new FieldRuleException("Some material is still with the job worker ({$left}): record it as returned or lost, or choose to write it off.");
            }

            if ((! $figures['accounted'] || $short) && (mb_strlen($note) < 3 || mb_strlen($note) > 500)) {
                throw ValidationException::withMessages(['note' => $figures['accounted']
                    ? 'Fewer processed units came back than expected: say why the order is being closed (3 to 500 characters).'
                    : 'Say why the material left with the job worker is being written off (3 to 500 characters).']);
            }

            if (! $figures['accounted']) {
                $entry = new JobWorkEntry;
                $entry->forceFill([
                    'company_id' => $fresh->company_id, 'job_work_order_id' => $fresh->id, 'kind' => 'receipt', 'document_no' => null,
                    'entry_key' => 'close-'.$fresh->id, 'recorded_by' => $actor->getKey(), 'recorded_at' => now(),
                ])->save();

                foreach ($figures['lines'] as $l) {
                    if (bccomp($l['with_worker'], '0', 3) > 0) {
                        $line = JobWorkLine::query()->findOrFail($l['id']);
                        $this->movement($entry, $line, Item::query()->findOrFail($l['item_id']), null, 'wasted', $l['with_worker'], $l['with_worker_value']);
                    }
                }
            }

            $fresh->forceFill(['state' => 'completed', 'completed_at' => now(), 'completion_note' => $note === '' ? null : mb_substr($note, 0, 500), 'updated_by' => $actor->getKey()])->save();
            activity('job_work')->causedBy($actor)->performedOn($fresh)->event('completed')->withProperties(['good' => $figures['good'], 'written_off' => ! $figures['accounted']])->log('completed');

            return $fresh->refresh();
        });
    }

    /**
     * @throws FieldRuleException
     * @throws ValidationException
     */
    public function cancel(JobWorkOrder $order, string $reason, User $actor): JobWorkOrder
    {
        $reason = trim((string) preg_replace('/\s+/u', ' ', $reason));

        if (mb_strlen($reason) < 3 || mb_strlen($reason) > 500) {
            throw ValidationException::withMessages(['reason' => 'Please say why the order is being cancelled (3 to 500 characters).']);
        }

        return DB::transaction(function () use ($order, $reason, $actor) {
            $fresh = $this->lock($order);
            $this->assertBranch($fresh, $actor);

            if ($fresh->isFinished()) {
                throw new FieldRuleException('This order is already finished.');
            }

            if (JobWorkEntry::query()->where('job_work_order_id', $fresh->id)->exists()) {
                throw new FieldRuleException('Material has been sent on this order, so it cannot be cancelled: record what comes back and complete it.');
            }

            $fresh->forceFill(['state' => 'cancelled', 'cancelled_at' => now(), 'cancel_reason' => $reason, 'updated_by' => $actor->getKey()])->save();
            activity('job_work')->causedBy($actor)->performedOn($fresh)->event('cancelled')->withProperties(['reason' => $reason])->log('cancelled');

            return $fresh->refresh();
        });
    }

    // ---- internals ------------------------------------------------------------------------------------------------

    private function lock(JobWorkOrder $order): JobWorkOrder
    {
        return JobWorkOrder::query()->lockForUpdate()->findOrFail($order->getKey());
    }

    /** @throws FieldRuleException */
    private function assertBranch(JobWorkOrder $order, User $actor): void
    {
        $reach = $this->tenant->accessibleLocationIdsFor($actor, (int) $order->company_id);

        if ($reach !== null && ! in_array((int) $order->location_id, $reach, true)) {
            throw new FieldRuleException('That is a branch you do not work in.');
        }
    }

    private function movement(JobWorkEntry $entry, JobWorkLine $line, Item $item, ?Batch $batch, string $movement, string $quantity, string $value): JobWorkEntryLine
    {
        $row = new JobWorkEntryLine;
        $row->forceFill([
            'company_id' => $entry->company_id, 'job_work_entry_id' => $entry->id, 'job_work_line_id' => $line->id, 'item_id' => $item->getKey(),
            'batch_id' => $batch?->getKey(), 'movement' => $movement, 'quantity' => $quantity, 'value' => $value,
        ])->save();

        return $row;
    }

    /**
     * The batch named for an item tracked by batch (a batch of that item), or null for an item that is not. A problem is added to `$errors`.
     *
     * @param  array<string, string>  $errors
     */
    private function batchOf(Item $item, mixed $batchId, string $field, array &$errors): ?Batch
    {
        if ($item->tracking !== 'batch') {
            return null;
        }

        $batch = is_numeric($batchId) ? Batch::query()->where('item_id', $item->getKey())->find((int) $batchId) : null;

        if ($batch === null) {
            $errors[$field] = "{$item->name} is tracked by batch: choose the batch.";
        }

        return $batch;
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{location_id: int, header: array<string, mixed>, lines: list<array{item: Item, planned: string}>}
     *
     * @throws ValidationException
     */
    private function validated(array $input, User $actor): array
    {
        $errors = [];
        $companyId = (int) $this->tenant->activeCompanyId();
        $locationId = is_numeric($input['location_id'] ?? null) ? (int) $input['location_id'] : 0;
        $reach = $this->tenant->accessibleLocationIdsFor($actor, $companyId);

        if (Location::query()->whereKey($locationId)->where('status', 'active')->doesntExist() || ($reach !== null && ! in_array($locationId, $reach, true))) {
            $errors['location_id'] = 'Choose a branch you work in.';
        }

        $supplier = is_numeric($input['supplier_ledger_id'] ?? null) ? $this->ledgers->usable((int) $input['supplier_ledger_id'], LedgerType::Supplier) : null;

        if ($supplier === null) {
            $errors['supplier_ledger_id'] = 'Choose an approved, active supplier as the job worker.';
        }

        $process = trim((string) preg_replace('/\s+/u', ' ', (string) ($input['process'] ?? '')));

        if (mb_strlen($process) < 3 || mb_strlen($process) > 120) {
            $errors['process'] = 'Say what the job worker is to do, for example "Zinc plating" (3 to 120 characters).';
        }

        $output = is_numeric($input['output_item_id'] ?? null) ? $this->items->usable((int) $input['output_item_id']) : null;

        if ($output === null) {
            $errors['output_item_id'] = 'Choose the approved, active item that comes back processed.';
        }

        $expected = trim((string) ($input['expected_quantity'] ?? ''));

        if (preg_match('/^\d{1,12}(\.\d{1,3})?$/', $expected) !== 1 || bccomp($expected, '0', 3) <= 0) {
            $errors['expected_quantity'] = 'Enter how many processed units are expected back: greater than zero, up to 3 decimals.';
        }

        $rate = trim((string) ($input['rate'] ?? '')) === '' ? '0' : trim((string) $input['rate']);

        if (preg_match('/^\d{1,11}(\.\d{1,4})?$/', $rate) !== 1) {
            $errors['rate'] = 'Enter the job charge per processed unit (₹, up to 4 decimals), or 0.';
        }

        $lead = $supplier === null || $supplier->lead_time_days === null ? 7 : max(0, (int) $supplier->lead_time_days);   // the expected date defaults to today plus the job worker's lead time
        $orderDate = (string) ($input['order_date'] ?? '') === '' ? now()->toDateString() : (string) $input['order_date'];
        $expectedDate = (string) ($input['expected_date'] ?? '') === '' ? now()->addDays($lead)->toDateString() : (string) $input['expected_date'];

        foreach (['order_date' => $orderDate, 'expected_date' => $expectedDate] as $field => $value) {
            $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $value);

            if ($parsed === false || $parsed->format('Y-m-d') !== $value) {
                $errors[$field] = 'Enter a valid date.';
            }
        }

        if (! isset($errors['order_date']) && $orderDate > now()->toDateString()) {
            $errors['order_date'] = 'The order date cannot be in the future.';
        }

        if (! isset($errors['order_date']) && ! isset($errors['expected_date']) && $expectedDate < $orderDate) {
            $errors['expected_date'] = 'The expected date cannot be before the order date.';
        }

        $remarks = trim((string) ($input['remarks'] ?? ''));

        if (mb_strlen($remarks) > 1000) {
            $errors['remarks'] = 'Remarks can be at most 1000 characters.';
        }

        $rows = array_values((array) ($input['lines'] ?? []));
        $lines = [];
        $seen = [];

        if ($rows === []) {
            $errors['lines'] = 'Add at least one item to send.';
        } elseif (count($rows) > self::MAX_LINES) {
            $errors['lines'] = 'An order can send at most '.self::MAX_LINES.' items.';
        }

        foreach (array_slice($rows, 0, self::MAX_LINES) as $i => $row) {
            $row = (array) $row;
            $item = is_numeric($row['item_id'] ?? null) ? $this->items->usable((int) $row['item_id']) : null;

            if ($item === null) {
                $errors["lines.$i.item_id"] = 'Choose an approved, active item to send.';

                continue;
            }

            if (isset($seen[$item->getKey()])) {
                $errors["lines.$i.item_id"] = 'This item is already on the order: add its quantity to the first line.';

                continue;
            }

            $seen[$item->getKey()] = true;
            $planned = trim((string) ($row['planned_quantity'] ?? ''));

            if (preg_match('/^\d{1,12}(\.\d{1,3})?$/', $planned) !== 1 || bccomp($planned, '0', 3) <= 0) {
                $errors["lines.$i.planned_quantity"] = 'Enter how much to send: greater than zero, up to 3 decimals.';

                continue;
            }

            $lines[] = ['item' => $item, 'planned' => bcadd($planned, '0', 3)];
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return [
            'location_id' => $locationId,
            'header' => [
                'order_date' => $orderDate, 'expected_date' => $expectedDate, 'supplier_ledger_id' => $supplier->getKey(), 'supplier_name' => $supplier->name, 'process' => $process,
                'output_item_id' => $output->getKey(), 'output_item_name' => $output->name, 'expected_quantity' => bcadd($expected, '0', 3), 'rate' => bcadd($rate, '0', 4),
                'remarks' => $remarks === '' ? null : $remarks,
            ],
            'lines' => $lines,
        ];
    }

    /** @param  list<array{item: Item, planned: string}>  $lines */
    private function writeLines(JobWorkOrder $order, array $lines, string $expected): void
    {
        foreach ($lines as $n => $line) {
            $row = new JobWorkLine;
            $row->forceFill([
                'company_id' => $order->company_id, 'job_work_order_id' => $order->getKey(), 'line_no' => $n + 1, 'item_id' => $line['item']->getKey(), 'item_name' => $line['item']->name,
                'planned_quantity' => $line['planned'], 'per_output' => bcadd(bcdiv($line['planned'], $expected, 8), '0.0000005', 6),
            ])->save();
        }
    }

    /** @throws ValidationException */
    private function optionalQuantity(mixed $value, string $field): string
    {
        $value = trim(is_scalar($value) ? (string) $value : '');

        if ($value === '') {
            return '0.000';
        }

        if (preg_match('/^\d{1,12}(\.\d{1,3})?$/', $value) !== 1) {
            throw ValidationException::withMessages([$field => 'Enter a quantity (a number, up to 3 decimals), or leave it empty.']);
        }

        return bcadd($value, '0', 3);
    }

    /** @throws ValidationException */
    private function key(string $key): string
    {
        if (preg_match('/^[A-Za-z0-9_\-]{8,40}$/', $key) !== 1) {
            throw ValidationException::withMessages(['entry' => 'This form is out of date: reload the page and try again.']);
        }

        return $key;
    }

    private function plain(string $quantity): string
    {
        return rtrim(rtrim($quantity, '0'), '.') ?: '0';
    }
}

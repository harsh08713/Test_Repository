<?php

namespace App\Modules\Procurement\Services;

use App\Models\User;
use App\Modules\CRM\Exceptions\FieldRuleException;
use App\Modules\Inventory\Models\Batch;
use App\Modules\Masters\Models\Item;
use App\Modules\Masters\Models\Unit;
use App\Modules\Masters\Services\UomConverter;
use App\Modules\Procurement\Models\Grn;
use App\Modules\Procurement\Models\GrnItem;
use App\Modules\Procurement\Models\PurchaseReturn;
use App\Modules\Procurement\Models\PurchaseReturnItem;
use App\Modules\Shared\Enums\DocumentType;
use App\Modules\Shared\Services\NumberSeriesService;
use App\Modules\Shared\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Makes and changes purchase returns — the one door for their data.
 *
 * A return is made against one goods receipt that is **approved and in stock**, in the receipt's branch, to its supplier. Each receipt line can send back:
 *  - **accepted** goods — they leave stock when the return is approved (PurchaseReturnPoster), from the batch the receipt brought in; at most what was accepted;
 *  - **rejected** goods — refused at the receipt, so never in stock; they are only debited; at most what was rejected.
 * What is still returnable of a line is what was accepted (or rejected) less what other returns have taken that are **pending or approved** — a draft or a
 * rejected return reserves nothing. Accepted goods must also be on hand at the branch (in that batch). Both are checked when the return is saved and again,
 * under the receipt's row lock, when it is sent for approval.
 *
 * Every line is valued at the **receipt line's own cost per base unit** (the order's rate), never today's: amount = base quantity × that cost, to the paisa.
 * No GST: purchase orders carry none yet, so the debit note is before tax and says so.
 *
 * Input: ['return_date' => 'Y-m-d' (optional, today), 'reason' => string, 'vehicle_no' => string|null, 'lines' => ['accepted' => [receipt line id => quantity], 'rejected' => [...]]]
 */
final class PurchaseReturnService
{
    public const KINDS = ['accepted', 'rejected'];

    public function __construct(
        private readonly TenantContext $tenant,
        private readonly NumberSeriesService $numbers,
        private readonly UomConverter $units,
    ) {}

    /**
     * How much of each receipt line can still go back, in the receipt's unit.
     *
     * @return array<string, string> "{receipt line id}:{accepted|rejected}" => quantity (3 decimals)
     */
    public function returnable(Grn $grn, ?int $exceptReturnId = null): array
    {
        $taken = DB::table('purchase_return_items as i')
            ->join('purchase_returns as r', 'r.id', '=', 'i.purchase_return_id')
            ->where('r.grn_id', $grn->getKey())
            ->whereIn('r.approval_status', ['pending', 'approved'])
            ->when($exceptReturnId !== null, fn ($q) => $q->where('r.id', '<>', $exceptReturnId))
            ->groupBy('i.grn_item_id', 'i.kind')
            ->selectRaw('i.grn_item_id as line, i.kind, sum(i.quantity) as quantity')
            ->get()
            ->mapWithKeys(fn (object $r) => ["{$r->line}:{$r->kind}" => (string) $r->quantity]);

        $left = [];

        foreach (GrnItem::query()->where('grn_id', $grn->getKey())->get(['id', 'accepted_quantity', 'rejected_quantity']) as $line) {
            $left["{$line->id}:accepted"] = bcsub((string) $line->accepted_quantity, $taken["{$line->id}:accepted"] ?? '0', 3);
            $left["{$line->id}:rejected"] = bcsub((string) $line->rejected_quantity, $taken["{$line->id}:rejected"] ?? '0', 3);
        }

        return $left;
    }

    /**
     * Value the lines without saving: what the form shows while it is filled in. Errors are collected, not thrown.
     *
     * @param  array<string, mixed>  $quantities  ['accepted' => [line id => typed], 'rejected' => [...]]
     * @return array{lines: list<array{grn_line: GrnItem, kind: string, quantity: string, base_quantity: string, unit_cost: string, amount: string, batch: Batch|null}>, total: string, stock_value: string, errors: array<string, string>}
     */
    public function preview(Grn $grn, array $quantities, ?int $exceptReturnId = null): array
    {
        $left = $this->returnable($grn, $exceptReturnId);
        $receiptLines = GrnItem::query()->with(['unit:id,code,name,decimal_allowed'])->where('grn_id', $grn->getKey())->orderBy('line_no')->get()->keyBy('id');
        $lines = [];
        $errors = [];
        $wanted = [];   // stock pool => base quantity this return takes out
        $total = '0.00';
        $fromStock = '0.00';

        foreach (self::KINDS as $kind) {
            foreach ((array) ($quantities[$kind] ?? []) as $lineId => $typed) {
                $typed = trim((string) $typed);

                if ($typed === '' || (is_numeric($typed) && bccomp($typed, '0', 3) === 0)) {
                    continue;
                }

                $key = "lines.{$kind}.{$lineId}";
                $line = $receiptLines->get((int) $lineId);

                if ($line === null) {
                    $errors[$key] = 'That is not a line of this receipt.';

                    continue;
                }

                if (preg_match('/^\d{1,12}(\.\d{1,3})?$/', $typed) !== 1 || bccomp($typed, '0', 3) <= 0) {
                    $errors[$key] = 'Enter a quantity greater than zero, with up to 3 decimals.';

                    continue;
                }

                $quantity = bcadd($typed, '0', 3);

                if ($line->unit instanceof Unit && ! $this->units->accepts($line->unit, $quantity)) {
                    $errors[$key] = "{$line->unit->name} cannot be split: enter a whole number.";

                    continue;
                }

                $still = $left["{$line->id}:{$kind}"] ?? '0';

                if (bccomp($quantity, $still, 3) > 0) {
                    $errors[$key] = 'Only '.$this->plain($still).' of this line '.($kind === 'accepted' ? 'that was accepted' : 'that was rejected').' can still go back.';

                    continue;
                }

                $item = Item::query()->findOrFail($line->item_id);
                $base = $this->units->toBase($item, $quantity, $line->unit ?? Unit::query()->findOrFail($line->unit_id));
                $batch = $kind === 'accepted' && $item->tracking === 'batch' ? $this->batchOf($line) : null;

                if ($kind === 'accepted' && $item->tracking === 'batch' && $batch === null) {
                    $errors[$key] = "Batch {$line->batch_no} of {$item->name} is not in stock records.";

                    continue;
                }

                $amount = bcadd(bcmul($base, (string) $line->unit_cost, 7), '0.005', 2);
                $total = bcadd($total, $amount, 2);

                if ($kind === 'accepted') {
                    $pool = $item->getKey().':'.($batch?->getKey() ?? 0);
                    $wanted[$pool] = [$item, $batch, bcadd($wanted[$pool][2] ?? '0', $base, 3), $key];
                    $fromStock = bcadd($fromStock, $amount, 2);
                }

                $lines[] = ['grn_line' => $line, 'kind' => $kind, 'quantity' => $quantity, 'base_quantity' => $base, 'unit_cost' => (string) $line->unit_cost, 'amount' => $amount, 'batch' => $batch];
            }
        }

        // goods out of stock must be there to send
        foreach ($wanted as [$item, $batch, $base, $key]) {
            $onHand = $this->onHand($grn, $item, $batch);

            if (bccomp($base, $onHand, 3) > 0) {
                $errors[$key] ??= 'Only '.$this->plain($onHand).' of '.$item->name.($batch ? " (batch {$batch->batch_no})" : '').' is on hand at the branch.';
            }
        }

        return ['lines' => $lines, 'total' => $total, 'stock_value' => $fromStock, 'errors' => $errors];
    }

    /**
     * @param  array<string, mixed>  $input
     *
     * @throws FieldRuleException
     * @throws ValidationException
     */
    public function create(Grn $grn, array $input, User $actor): PurchaseReturn
    {
        return DB::transaction(function () use ($grn, $input, $actor) {
            $fresh = $this->lockedGrn($grn, $actor);
            $header = $this->header($fresh, $input);

            // The number first, before anything else is written.
            $number = $this->numbers->next(DocumentType::PurchaseReturn, (int) $fresh->location_id, now()->startOfDay());

            $valued = $this->valuedOrFail($fresh, $input, null);

            $return = new PurchaseReturn;
            $return->forceFill([
                'company_id' => (int) $fresh->company_id, 'location_id' => (int) $fresh->location_id, 'return_number' => $number,
                'grn_id' => $fresh->getKey(), 'purchase_order_id' => $fresh->purchase_order_id, 'supplier_ledger_id' => $fresh->supplier_ledger_id,
                'supplier_name' => $fresh->supplier_name, 'total_value' => $valued['total'], 'stock_value' => $valued['stock_value'],
                'created_by' => $actor->getKey(), 'updated_by' => $actor->getKey(),
            ])->forceFill($header);
            $return->save();

            $this->writeLines($return, $valued['lines'], $actor);

            activity('purchase_returns')->causedBy($actor)->performedOn($return)->event('created')
                ->withProperties(['receipt' => $fresh->grn_number, 'total_value' => (string) $return->total_value])->log('created');

            return $return->refresh();
        }, 3);
    }

    /**
     * Change a draft (or a returned) purchase return.
     *
     * @param  array<string, mixed>  $input
     *
     * @throws FieldRuleException
     * @throws ValidationException
     */
    public function update(PurchaseReturn $return, array $input, User $actor): PurchaseReturn
    {
        return DB::transaction(function () use ($return, $input, $actor) {
            $fresh = PurchaseReturn::query()->lockForUpdate()->findOrFail($return->getKey());

            if (! $fresh->isEditableByWorkflow()) {
                throw new FieldRuleException('A purchase return that is waiting for approval or approved cannot be changed.');
            }

            $grn = $this->lockedGrn($fresh->grn, $actor);
            $header = $this->header($grn, $input);
            $valued = $this->valuedOrFail($grn, $input, (int) $fresh->getKey());

            $fresh->items()->get()->each->forceDelete();   // outright, not soft: the old lines must free their unique keys (line number, receipt line)
            $fresh->forceFill(['updated_by' => $actor->getKey(), 'total_value' => $valued['total'], 'stock_value' => $valued['stock_value']] + $header)->save();
            $this->writeLines($fresh, $valued['lines'], $actor);

            activity('purchase_returns')->causedBy($actor)->performedOn($fresh)->event('updated')
                ->withProperties(['total_value' => (string) $fresh->total_value])->log('updated');

            return $fresh->refresh();
        }, 3);
    }

    /** Why a return cannot be sent for approval right now, or null. Locks the receipt so the answer holds until the submission commits. */
    public function problemBeforeSubmit(PurchaseReturn $return): ?string
    {
        $grn = Grn::query()->lockForUpdate()->find($return->grn_id);

        if ($grn === null || ! $grn->isApproved() || $grn->posted_at === null) {
            return 'The goods receipt is no longer approved and in stock, so nothing can be returned against it.';
        }

        $lines = $return->items()->get();
        $input = ['accepted' => [], 'rejected' => []];

        foreach ($lines as $line) {
            $input[$line->kind][$line->grn_item_id] = (string) $line->quantity;
        }

        $valued = $this->preview($grn, $input, (int) $return->getKey());

        if ($valued['errors'] !== []) {
            return 'This return asks for more than the receipt still allows or than is on hand: '.implode(' ', array_slice(array_values($valued['errors']), 0, 3));
        }

        return null;
    }

    // ---- internals ------------------------------------------------------------------------------------------------

    /** @throws FieldRuleException */
    private function lockedGrn(Grn $grn, User $actor): Grn
    {
        $fresh = Grn::query()->lockForUpdate()->findOrFail($grn->getKey());
        $reach = $this->tenant->accessibleLocationIdsFor($actor, (int) $fresh->company_id);

        if ($reach !== null && ! in_array((int) $fresh->location_id, $reach, true)) {
            throw new FieldRuleException('This is in a branch you do not work in.');
        }

        if (! $fresh->isApproved() || $fresh->posted_at === null) {
            throw new FieldRuleException('Goods can be returned only against a receipt that is approved and in stock.');
        }

        return $fresh;
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{return_date: string, reason: string, vehicle_no: string|null}
     *
     * @throws ValidationException
     */
    private function header(Grn $grn, array $input): array
    {
        $errors = [];
        $reason = trim((string) preg_replace('/\s+/u', ' ', (string) ($input['reason'] ?? '')));
        $date = trim((string) ($input['return_date'] ?? '')) === '' ? now()->toDateString() : trim((string) $input['return_date']);
        $vehicle = strtoupper((string) preg_replace('/[\s\-]+/', '', (string) ($input['vehicle_no'] ?? '')));

        if (mb_strlen($reason) < 3 || mb_strlen($reason) > 1000) {
            $errors['reason'] = 'Please say why the goods go back (3 to 1000 characters).';
        }

        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);

        if ($parsed === false || $parsed->format('Y-m-d') !== $date) {
            $errors['return_date'] = 'Enter a valid date.';
        } elseif ($date < $grn->grn_date->toDateString() || $date > now()->toDateString()) {
            $errors['return_date'] = 'The date must be between the receipt date and today.';
        }

        if ($vehicle !== '' && preg_match('/^[A-Z0-9]{4,15}$/', $vehicle) !== 1) {
            $errors['vehicle_no'] = 'Enter the vehicle number as letters and digits (for example GJ01AB1234), or leave it empty.';
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return ['return_date' => $date, 'reason' => $reason, 'vehicle_no' => $vehicle === '' ? null : $vehicle];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{lines: list<array<string, mixed>>, total: string, stock_value: string, errors: array<string, string>}
     *
     * @throws ValidationException
     */
    private function valuedOrFail(Grn $grn, array $input, ?int $exceptReturnId): array
    {
        $valued = $this->preview($grn, (array) ($input['lines'] ?? []), $exceptReturnId);

        if ($valued['errors'] !== []) {
            throw ValidationException::withMessages($valued['errors']);
        }

        if ($valued['lines'] === []) {
            throw ValidationException::withMessages(['lines' => 'Enter the quantity to send back on at least one line.']);
        }

        return $valued;
    }

    /** @param  list<array<string, mixed>>  $lines */
    private function writeLines(PurchaseReturn $return, array $lines, User $actor): void
    {
        foreach ($lines as $i => $l) {
            /** @var GrnItem $source */
            $source = $l['grn_line'];
            /** @var Batch|null $batch */
            $batch = $l['batch'];

            $line = new PurchaseReturnItem;
            $line->forceFill([
                'company_id' => (int) $return->company_id, 'purchase_return_id' => $return->getKey(), 'grn_item_id' => $source->getKey(), 'line_no' => $i + 1,
                'kind' => $l['kind'], 'item_id' => $source->item_id, 'unit_id' => $source->unit_id, 'item_name' => $source->item_name,
                'quantity' => $l['quantity'], 'base_quantity' => $l['base_quantity'], 'unit_cost' => $l['unit_cost'], 'amount' => $l['amount'],
                'batch_id' => $batch?->getKey(), 'batch_no' => $source->batch_no,
                'created_by' => $actor->getKey(), 'updated_by' => $actor->getKey(),
            ])->save();
        }
    }

    /** The batch a receipt line brought in (GrnPoster made it when the receipt was posted). */
    private function batchOf(GrnItem $line): ?Batch
    {
        return $line->batch_no === null ? null : Batch::query()->where('item_id', $line->item_id)->where('batch_no', $line->batch_no)->first();
    }

    private function onHand(Grn $grn, Item $item, ?Batch $batch): string
    {
        $quantity = DB::table('stock_balances')->where(['company_id' => $grn->company_id, 'location_id' => $grn->location_id, 'item_id' => $item->getKey(), 'batch_key' => $batch?->getKey() ?? 0])
            ->value('quantity');

        return bcadd((string) ($quantity ?? '0'), '0', 3);
    }

    private function plain(string $quantity): string
    {
        return rtrim(rtrim($quantity, '0'), '.') ?: '0';
    }
}

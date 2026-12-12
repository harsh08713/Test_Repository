<?php

namespace App\Modules\Procurement\Services;

use App\Models\User;
use App\Modules\CRM\Exceptions\FieldRuleException;
use App\Modules\Masters\Models\Department;
use App\Modules\Masters\Models\Item;
use App\Modules\Masters\Models\Unit;
use App\Modules\Masters\Services\CostResolver;
use App\Modules\Masters\Services\ItemLookup;
use App\Modules\Masters\Services\UomConverter;
use App\Modules\Procurement\Models\PurchaseRequisition;
use App\Modules\Procurement\Models\PurchaseRequisitionItem;
use App\Modules\Production\Services\MaterialPlanner;
use App\Modules\Shared\Enums\DocumentType;
use App\Modules\Shared\Models\Location;
use App\Modules\Shared\Services\NumberSeriesService;
use App\Modules\Shared\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Raises and changes purchase requisitions — the one door for their data.
 *
 * A requisition asks for **approved, active items** (ItemLookup), each once, in a unit the item has, for **one branch the person works in**, by a date, with a
 * purpose and optionally the department that wants them. The quantity is also kept in the item's base unit (UomConverter, exact): ordering is measured in
 * base units. Each line carries an **estimate** from `CostResolver` (moving average or standard cost, per the company's costing method) — null when the item has
 * no cost, never zero — and the requisition's estimated value (what approval levels by amount read) adds only the lines that have one.
 *
 * Approval goes through ApprovalService (maker–checker). An approved, open requisition is ordered by Purchase on purchase orders
 * (PurchaseOrderService links the order line to the requisition line, under this requisition's row lock); what has been ordered is only RequisitionFigures.
 * **Close** says the rest is no longer wanted (approved ones); **cancel** withdraws one that nothing has been ordered against.
 *
 * Input: ['location_id', 'requisition_date' (today), 'needed_by', 'department_id', 'purpose', 'priority' (normal|urgent), 'source' (manual|reorder|plan), 'remarks',
 *         'items' => [['item_id', 'unit_id', 'quantity', 'notes'], …]]
 */
final class PurchaseRequisitionService
{
    public const MAX_LINES = 60;

    public function __construct(
        private readonly TenantContext $tenant,
        private readonly NumberSeriesService $numbers,
        private readonly ItemLookup $items,
        private readonly UomConverter $units,
        private readonly CostResolver $costs,
        private readonly RequisitionFigures $figures,
    ) {}

    /**
     * @param  array<string, mixed>  $input
     *
     * @throws ValidationException
     */
    public function create(array $input, User $actor): PurchaseRequisition
    {
        $data = $this->validated($input, $actor);

        return DB::transaction(function () use ($data, $actor) {
            $number = $this->numbers->next(DocumentType::PurchaseRequisition, $data['location_id'], now()->startOfDay());   // the number first: requests queue on the series

            $requisition = new PurchaseRequisition;
            $requisition->forceFill([
                'company_id' => (int) $this->tenant->activeCompanyId(), 'location_id' => $data['location_id'], 'requisition_number' => $number,
                'created_by' => $actor->getKey(), 'updated_by' => $actor->getKey(),
            ] + $data['header']);
            $requisition->save();

            $this->writeLines($requisition, $data['lines'], $actor);

            activity('purchase_requisitions')->causedBy($actor)->performedOn($requisition)->event('created')
                ->withProperties(['lines' => count($data['lines']), 'estimated_value' => (string) $requisition->estimated_value, 'source' => $requisition->source])->log('created');

            return $requisition->refresh();
        }, 3);
    }

    /**
     * @param  array<string, mixed>  $input
     *
     * @throws ValidationException
     * @throws FieldRuleException
     */
    public function update(PurchaseRequisition $requisition, array $input, User $actor): PurchaseRequisition
    {
        return DB::transaction(function () use ($requisition, $input, $actor) {
            $fresh = PurchaseRequisition::query()->lockForUpdate()->findOrFail($requisition->getKey());

            if (! $fresh->isEditableByWorkflow() || ! $fresh->isOpen()) {
                throw new FieldRuleException('A requisition that is waiting for approval, approved, closed or cancelled cannot be changed.');
            }

            $data = $this->validated(['source' => $fresh->source] + $input, $actor);

            $fresh->items()->get()->each->forceDelete();   // outright, not soft: the old lines must free their unique keys (line number, item)
            $fresh->forceFill(['location_id' => $data['location_id'], 'updated_by' => $actor->getKey()] + $data['header'])->save();
            $this->writeLines($fresh, $data['lines'], $actor);

            activity('purchase_requisitions')->causedBy($actor)->performedOn($fresh)->event('updated')
                ->withProperties(['lines' => count($data['lines']), 'estimated_value' => (string) $fresh->estimated_value])->log('updated');

            return $fresh->refresh();
        }, 3);
    }

    /**
     * Withdraw a requisition nothing has been ordered against — a draft, one sent back, or an approved one whose need went away before any order was made.
     * Not while it waits for a decision.
     *
     * @throws FieldRuleException
     * @throws ValidationException
     */
    public function cancel(PurchaseRequisition $requisition, string $reason, User $actor): PurchaseRequisition
    {
        $reason = $this->reason($reason, 'cancelled');

        return DB::transaction(function () use ($requisition, $reason, $actor) {
            $fresh = PurchaseRequisition::query()->lockForUpdate()->findOrFail($requisition->getKey());
            $this->assertBranch($fresh->location_id, (int) $fresh->company_id, $actor);

            if (! $fresh->isOpen()) {
                throw new FieldRuleException('This requisition is already closed or cancelled.');
            }

            if ($fresh->isPendingApproval()) {
                throw new FieldRuleException('This requisition is waiting for approval: wait for the decision before cancelling it.');
            }

            $lineIds = $fresh->items()->pluck('id')->map(fn ($id) => (int) $id)->all();

            if ($this->figures->onOrders($lineIds, null, lock: true) !== []) {
                throw new FieldRuleException('Items of this requisition are already on a purchase order. Cancel those orders first, or close the requisition so nothing more is ordered.');
            }

            $fresh->forceFill(['state' => 'cancelled', 'closed_at' => now(), 'close_reason' => $reason, 'closed_by' => $actor->getKey(), 'updated_by' => $actor->getKey()])->save();

            activity('purchase_requisitions')->causedBy($actor)->performedOn($fresh)->event('cancelled')->withProperties(['reason' => $reason])->log('cancelled');

            return $fresh->refresh();
        }, 3);
    }

    /**
     * Close an approved requisition: whatever is still open is no longer wanted. What is already on orders stays ordered.
     *
     * @throws FieldRuleException
     * @throws ValidationException
     */
    public function close(PurchaseRequisition $requisition, string $reason, User $actor): PurchaseRequisition
    {
        $reason = $this->reason($reason, 'closed');

        return DB::transaction(function () use ($requisition, $reason, $actor) {
            $fresh = PurchaseRequisition::query()->lockForUpdate()->findOrFail($requisition->getKey());   // the same lock an order takes to add a line from it
            $this->assertBranch($fresh->location_id, (int) $fresh->company_id, $actor);

            if (! $fresh->isOrderable()) {
                throw new FieldRuleException('Only an approved, open requisition can be closed.');
            }

            $open = collect($this->figures->lines($fresh))->reduce(fn (string $sum, array $l) => bcadd($sum, $l['open'], 3), '0.000');

            $fresh->forceFill(['state' => 'closed', 'closed_at' => now(), 'close_reason' => $reason, 'closed_by' => $actor->getKey(), 'updated_by' => $actor->getKey()])->save();

            activity('purchase_requisitions')->causedBy($actor)->performedOn($fresh)->event('closed')->withProperties(['reason' => $reason, 'open_base_quantity' => $open])->log('closed');

            return $fresh->refresh();
        }, 3);
    }

    /** Why a requisition cannot be sent for approval right now, or null. */
    public function problemBeforeSubmit(PurchaseRequisition $requisition): ?string
    {
        if ($requisition->needed_by->toDateString() < now()->toDateString()) {
            return 'The date the items are needed by has passed: change it before sending the requisition.';
        }

        foreach ($requisition->items()->get() as $line) {
            if ($this->items->usable((int) $line->item_id) === null) {
                return "Line {$line->line_no} ({$line->item_name}) is no longer an approved, active item.";
            }
        }

        return null;
    }

    /**
     * Lines to start a requisition with, from a suggestion the person can already see: the **reorder list** of a branch (its suggested quantity) or the **material
     * plan** of a branch (the shortage of items to buy, for every open production order there). What is already asked for on waiting or approved requisitions is
     * taken off, so a second requisition does not ask twice. Quantities are in the item's base unit, rounded up to a whole unit where the unit cannot be split. A
     * starting point only: the form shows them and the person saves (or changes) them through `create()`, which checks everything again.
     *
     * @return list<array{item_id: string, unit_id: string, quantity: string, item_label: string}>
     */
    public function suggest(string $from, int $locationId, User $actor): array
    {
        $companyId = (int) $this->tenant->activeCompanyId();
        $reach = $this->tenant->accessibleLocationIdsFor($actor, $companyId);

        if (($reach !== null && ! in_array($locationId, $reach, true)) || Location::query()->whereKey($locationId)->doesntExist()) {
            return [];
        }

        $wanted = [];

        if ($from === 'reorder') {
            foreach (app(ReorderSuggestions::class)->forCompany($companyId, $locationId) as $row) {
                $wanted[$row['item_id']] = $row['suggested'];
            }
        } elseif ($from === 'plan') {
            foreach (app(MaterialPlanner::class)->plan(null, [], $locationId)['rows'] as $row) {
                if (($row['action'] ?? null) === 'buy' && (int) $row['location_id'] === $locationId) {
                    $wanted[(int) $row['item_id']] = bcadd($wanted[(int) $row['item_id']] ?? '0', (string) $row['shortage'], 3);
                }
            }
        }

        $asked = $this->figures->requested($companyId, [$locationId], array_keys($wanted));
        $rows = [];

        foreach ($wanted as $itemId => $quantity) {
            $left = RequisitionFigures::openOf($quantity, $asked[$itemId][$locationId] ?? '0');
            $item = $this->items->usable((int) $itemId);

            if ($item === null || bccomp($left, '0', 3) <= 0 || $item->baseUnit === null) {
                continue;
            }

            if (! $this->units->accepts($item->baseUnit, $left)) {
                $left = bcadd(bcadd($left, '0', 0), bccomp(bcsub($left, bcadd($left, '0', 0), 3), '0', 3) > 0 ? '1' : '0', 0);   // a part of a whole unit: round up
            }

            $rows[] = ['item_id' => (string) $item->id, 'unit_id' => (string) $item->base_unit_id, 'quantity' => rtrim(rtrim($this->units->normalise($left), '0'), '.'), 'item_label' => trim($item->code.' · '.$item->name)];

            if (count($rows) >= self::MAX_LINES) {
                break;
            }
        }

        return $rows;
    }

    // ---- internals ------------------------------------------------------------------------------------------------

    /**
     * @param  array<string, mixed>  $input
     * @return array{location_id: int, header: array<string, mixed>, lines: list<array<string, mixed>>}
     *
     * @throws ValidationException
     */
    private function validated(array $input, User $actor): array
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
        }

        // dates
        $date = (string) ($input['requisition_date'] ?? '') === '' ? $today : (string) $input['requisition_date'];
        $neededBy = (string) ($input['needed_by'] ?? '');

        foreach (['requisition_date' => $date, 'needed_by' => $neededBy] as $field => $value) {
            $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);

            if ($parsed === false || $parsed->format('Y-m-d') !== $value) {
                $errors[$field] = $field === 'needed_by' ? 'Say by when the items are needed.' : 'Enter a valid date.';
            }
        }

        if (! isset($errors['requisition_date']) && $date > $today) {
            $errors['requisition_date'] = 'The requisition date cannot be in the future.';
        }

        if (! isset($errors['requisition_date']) && ! isset($errors['needed_by']) && $neededBy < $date) {
            $errors['needed_by'] = 'The items cannot be needed before the requisition is raised.';
        }

        // department (optional) — a plain master of this company, active
        $departmentId = null;

        if (($input['department_id'] ?? '') !== '' && ($input['department_id'] ?? null) !== null) {
            $department = is_numeric($input['department_id']) ? Department::query()->whereKey((int) $input['department_id'])->where('status', 'active')->first() : null;

            if ($department === null) {
                $errors['department_id'] = 'Choose an active department, or leave it blank.';
            } else {
                $departmentId = (int) $department->getKey();
            }
        }

        $purpose = trim((string) preg_replace('/\s+/u', ' ', (string) ($input['purpose'] ?? '')));
        $remarks = trim((string) ($input['remarks'] ?? ''));
        $priority = (string) ($input['priority'] ?? 'normal');
        $source = (string) ($input['source'] ?? 'manual');

        if (mb_strlen($purpose) < 3 || mb_strlen($purpose) > 1000) {
            $errors['purpose'] = 'Say what the items are for (3 to 1000 characters).';
        }

        if (mb_strlen($remarks) > 1000) {
            $errors['remarks'] = 'Remarks can be at most 1000 characters.';
        }

        if (! array_key_exists($priority, PurchaseRequisition::PRIORITIES)) {
            $errors['priority'] = 'Choose normal or urgent.';
        }

        if (! array_key_exists($source, PurchaseRequisition::SOURCES)) {
            $source = 'manual';   // where the lines were suggested is a label, not a rule: anything else is simply typed in
        }

        // lines
        $rows = array_values((array) ($input['items'] ?? []));
        $lines = [];
        $seen = [];
        $estimate = '0.00';
        $withoutCost = 0;

        if ($rows === []) {
            $errors['items'] = 'Add at least one item.';
        } elseif (count($rows) > self::MAX_LINES) {
            $errors['items'] = 'A requisition can have at most '.self::MAX_LINES.' lines.';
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
                $errors["$key.item_id"] = 'This item is already on line '.$seen[$item->getKey()].': enter each item once.';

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
            $cost = $location === null ? null : $this->costs->unitCost($item, $unit, $locationId);
            $amount = $cost === null ? null : bcadd(bcmul($quantity, $cost['unit_cost'], 7), '0.005', 2);

            if ($amount === null) {
                $withoutCost++;
            } else {
                $estimate = bcadd($estimate, $amount, 2);
            }

            $lines[] = [
                'item_id' => $item->getKey(), 'unit_id' => $unit->getKey(), 'item_name' => $item->name, 'quantity' => $quantity,
                'base_quantity' => $this->units->toBase($item, $quantity, $unit), 'estimated_rate' => $cost['unit_cost'] ?? null, 'estimated_amount' => $amount,
                'notes' => $notes === '' ? null : $notes,
            ];
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return [
            'location_id' => $locationId,
            'header' => [
                'requisition_date' => $date, 'needed_by' => $neededBy, 'department_id' => $departmentId, 'purpose' => $purpose, 'priority' => $priority, 'source' => $source,
                'remarks' => $remarks === '' ? null : $remarks, 'estimated_value' => $estimate, 'lines_without_cost' => $withoutCost,
            ],
            'lines' => $lines,
        ];
    }

    private function unitOf(Item $item, int $unitId): ?Unit
    {
        if ($unitId === (int) $item->base_unit_id) {
            return $item->baseUnit;
        }

        return $item->uoms->firstWhere('unit_id', $unitId)?->unit;
    }

    /** @param  list<array<string, mixed>>  $lines */
    private function writeLines(PurchaseRequisition $requisition, array $lines, User $actor): void
    {
        foreach ($lines as $i => $l) {
            $line = new PurchaseRequisitionItem;
            $line->forceFill([
                'company_id' => (int) $requisition->company_id, 'purchase_requisition_id' => $requisition->getKey(), 'line_no' => $i + 1,
                'created_by' => $actor->getKey(), 'updated_by' => $actor->getKey(),
            ] + $l)->save();
        }
    }

    /** @throws ValidationException */
    private function reason(string $reason, string $what): string
    {
        $reason = trim((string) preg_replace('/\s+/u', ' ', $reason));

        if (mb_strlen($reason) < 3 || mb_strlen($reason) > 500) {
            throw ValidationException::withMessages(['reason' => "Please say why the requisition is being {$what} (3 to 500 characters)."]);
        }

        return $reason;
    }

    /** @throws FieldRuleException */
    private function assertBranch(int $locationId, int $companyId, User $actor): void
    {
        $reach = $this->tenant->accessibleLocationIdsFor($actor, $companyId);

        if ($reach !== null && ! in_array($locationId, $reach, true)) {
            throw new FieldRuleException('This is in a branch you do not work in.');
        }
    }
}

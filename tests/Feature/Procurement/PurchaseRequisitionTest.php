<?php

use App\Modules\CRM\Exceptions\FieldRuleException;
use App\Modules\Procurement\Http\Livewire\PurchaseOrderForm;
use App\Modules\Procurement\Http\Livewire\PurchaseRequisitionForm;
use App\Modules\Procurement\Http\Livewire\PurchaseRequisitionList;
use App\Modules\Procurement\Http\Livewire\PurchaseRequisitionShow;
use App\Modules\Procurement\Models\PurchaseOrder;
use App\Modules\Procurement\Models\PurchaseRequisition;
use App\Modules\Procurement\Models\PurchaseRequisitionItem;
use App\Modules\Procurement\Services\PurchaseOrderService;
use App\Modules\Procurement\Services\PurchaseRequisitionService;
use App\Modules\Procurement\Services\RequisitionFigures;
use App\Modules\Shared\Exceptions\ApprovalStateException;
use App\Modules\Shared\Models\Scopes\Tenancy;
use App\Modules\Shared\Services\ApprovalService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

/*
 * Purchase requisitions: raised by a department, approved by someone else, ordered by Purchase. Hand-calculated: the bolt's standard cost is ₹4 a Nos and
 * 1 Box = 100 Nos, so 2 Boxes are estimated at ₹800 and are 200 Nos open until an order takes them.
 */

beforeEach(function () {
    Carbon::setTestNow('2026-11-28 09:30:00');
    Notification::fake();

    $this->acme = makeCompany('ACME');
    seedDefaults($this->acme);
    $this->ahd = makeLocation($this->acme, 'AHD');
    $this->mum = makeLocation($this->acme, 'MUM');

    $this->purchase = makeUser(['Purchase User'], [$this->acme]);
    $this->store = makeUser(['Inventory User'], [$this->acme]);
    $this->accounts = makeUser(['Accounts User'], [$this->acme]);
    $this->plant = makeUser(['Operations User'], [$this->acme]);
    $this->bde = makeUser(['BDE / Field Salesperson'], [$this->acme]);

    $this->supplier = makeLedger($this->acme, $this->purchase, 'supplier', ['ledger' => ['name' => 'Steel Traders']], true, $this->accounts);
    $this->bolt = makeItem($this->acme, $this->purchase, ['item' => ['name' => 'MS Hex Bolt M10', 'standard_cost' => '4']], 'approved');
    $this->nut = makeItem($this->acme, $this->purchase, ['item' => ['name' => 'MS Hex Nut M10']], 'approved');   // no cost

    $this->do = fn (callable $call) => inCompany($this->acme, $call);
    $this->ask = fn ($item, string $qty, string $unit = 'NOS') => ['item_id' => (string) $item->id, 'unit_id' => (string) unitId($this->acme, $unit), 'quantity' => $qty];
    $this->raise = fn (array $items, array $over = [], $by = null) => ($this->do)(fn () => app(PurchaseRequisitionService::class)->create(
        ['location_id' => (string) $this->ahd->id, 'needed_by' => '2026-12-10', 'purpose' => 'Line 2 assembly', 'items' => $items, ...$over], $by ?? $this->store,
    ));
    $this->approved = fn (array $items, array $over = []) => approveDocument($this->acme, ($this->raise)($items, $over), $this->store, $this->plant);
    $this->lineOf = fn (PurchaseRequisition $r, int $n = 1) => PurchaseRequisitionItem::withoutGlobalScopes(Tenancy::SCOPES)->where('purchase_requisition_id', $r->id)->where('line_no', $n)->firstOrFail();
    $this->orderLine = fn (PurchaseRequisitionItem $l, string $qty, $item = null) => ['item_id' => (string) ($item ?? $this->bolt)->id, 'unit_id' => (string) unitId($this->acme, 'NOS'), 'quantity' => $qty, 'rate' => '4.5', 'requisition_item_id' => (string) $l->id];
    $this->order = fn (array $items, array $over = []) => ($this->do)(fn () => app(PurchaseOrderService::class)->create(
        ['location_id' => (string) $this->ahd->id, 'supplier_ledger_id' => (string) $this->supplier->id, 'items' => $items, ...$over], $this->purchase,
    ));
    $this->open = fn (PurchaseRequisition $r) => ($this->do)(fn () => array_values(array_column(app(RequisitionFigures::class)->lines($r->fresh()), 'open')));
    $this->toOrder = fn () => ($this->do)(fn () => PurchaseRequisition::query()->toOrder()->count());
});

afterEach(fn () => Carbon::setTestNow());

it('raises a numbered requisition with base quantities and an estimate that never invents a cost', function () {
    $r = ($this->raise)([($this->ask)($this->bolt, '2', 'BOX'), ($this->ask)($this->nut, '50')]);

    expect($r->requisition_number)->toBe('RQ/AHD/26-27/00001')->and($r->approval_status->value)->toBe('draft')->and($r->state)->toBe('open')
        ->and((string) $r->estimated_value)->toBe('800.00')->and($r->lines_without_cost)->toBe(1)
        ->and((string) ($this->lineOf)($r)->base_quantity)->toBe('200.000')->and(($this->lineOf)($r, 2)->estimated_amount)->toBeNull()
        ->and(($this->open)($r))->toBe(['0.000', '0.000']);   // nothing is open to order until it is approved
});

it('refuses a requisition that is not sensible', function () {
    $ok = [($this->ask)($this->bolt, '10')];
    $try = fn (array $items, array $over = []) => fn () => ($this->raise)($items, $over);

    expect($try([]))->toThrow(ValidationException::class)
        ->and($try([($this->ask)($this->bolt, '0')]))->toThrow(ValidationException::class)
        ->and($try([($this->ask)($this->bolt, '1.5')]))->toThrow(ValidationException::class)
        ->and($try([($this->ask)($this->bolt, '1'), ($this->ask)($this->bolt, '2')]))->toThrow(ValidationException::class)   // each item once
        ->and($try($ok, ['needed_by' => '2026-11-01']))->toThrow(ValidationException::class)
        ->and($try($ok, ['purpose' => '']))->toThrow(ValidationException::class)
        ->and($try($ok, ['location_id' => '999999']))->toThrow(ValidationException::class)
        ->and($try($ok, ['department_id' => '999999']))->toThrow(ValidationException::class)
        ->and(PurchaseRequisition::withoutGlobalScopes(Tenancy::SCOPES)->count())->toBe(0);
});

it('is approved by someone else, then locked', function () {
    $r = ($this->raise)([($this->ask)($this->bolt, '10')], [], $this->plant);

    ($this->do)(fn () => app(ApprovalService::class)->submit($r->fresh(), $this->plant));
    expect(fn () => ($this->do)(fn () => app(ApprovalService::class)->approve($r->fresh(), $this->plant)))->toThrow(Exception::class)   // never one's own
        ->and(fn () => ($this->do)(fn () => app(PurchaseRequisitionService::class)->update($r->fresh(), [], $this->plant)))->toThrow(FieldRuleException::class)
        ->and(fn () => ($this->lineOf)($r)->delete())->toThrow(LogicException::class)
        ->and(fn () => PurchaseRequisition::withoutGlobalScopes(Tenancy::SCOPES)->find($r->id)->delete())->toThrow(LogicException::class);
});

it('will not send a requisition whose need-by date has passed', function () {
    $r = ($this->raise)([($this->ask)($this->bolt, '10')]);
    Carbon::setTestNow('2026-12-20 09:00:00');

    expect(fn () => ($this->do)(fn () => app(ApprovalService::class)->submit($r->fresh(), $this->store)))->toThrow(ApprovalStateException::class, 'has passed');
});

it('is ordered in parts, never beyond what is open, and a cancelled order gives the quantity back', function () {
    $r = ($this->approved)([($this->ask)($this->bolt, '2', 'BOX')]);
    $line = ($this->lineOf)($r);
    expect(($this->open)($r))->toBe(['200.000'])->and(($this->toOrder)())->toBe(1);

    $first = ($this->order)([($this->orderLine)($line, '150')]);
    expect(($this->open)($r))->toBe(['50.000'])
        ->and(fn () => ($this->order)([($this->orderLine)($line, '51')]))->toThrow(ValidationException::class, 'still open');   // a draft order holds its quantity too

    ($this->order)([($this->orderLine)($line, '50')]);
    expect(($this->open)($r))->toBe(['0.000'])->and(($this->toOrder)())->toBe(0);

    ($this->do)(fn () => app(PurchaseOrderService::class)->cancel($first->fresh(), 'Supplier cannot deliver', $this->purchase));
    expect(($this->open)($r))->toBe(['150.000'])->and(($this->toOrder)())->toBe(1);

    // the numbers of refused orders were given back
    expect(PurchaseOrder::withoutGlobalScopes(Tenancy::SCOPES)->orderByDesc('id')->value('po_number'))->toBe('PO/AHD/26-27/00002');
});

it('lets an order be changed without counting its own old lines against it', function () {
    $r = ($this->approved)([($this->ask)($this->bolt, '100')]);
    $line = ($this->lineOf)($r);
    $po = ($this->order)([($this->orderLine)($line, '100')]);

    $changed = ($this->do)(fn () => app(PurchaseOrderService::class)->update($po->fresh(), ['location_id' => (string) $this->ahd->id, 'supplier_ledger_id' => (string) $this->supplier->id, 'items' => [($this->orderLine)($line, '90')]], $this->purchase));

    expect((int) $changed->items()->sole()->purchase_requisition_item_id)->toBe($line->id)->and(($this->open)($r))->toBe(['10.000']);
});

it('refuses a link to the wrong item, branch or an unapproved requisition, or by someone who cannot see requisitions', function () {
    $r = ($this->approved)([($this->ask)($this->bolt, '100')]);
    $line = ($this->lineOf)($r);
    $draftLine = ($this->lineOf)(($this->raise)([($this->ask)($this->bolt, '100')]));

    expect(fn () => ($this->order)([($this->orderLine)($line, '10', $this->nut)]))->toThrow(ValidationException::class)
        ->and(fn () => ($this->order)([($this->orderLine)($line, '10')], ['location_id' => (string) $this->mum->id]))->toThrow(ValidationException::class)
        ->and(fn () => ($this->order)([($this->orderLine)($draftLine, '10')]))->toThrow(ValidationException::class)
        ->and(fn () => ($this->order)([($this->orderLine)($line, '10'), ($this->orderLine)($line, '10')]))->toThrow(ValidationException::class);

    $this->purchase->roles->first()->revokePermissionTo('purchase_requisition.view');
    expect(fn () => ($this->order)([($this->orderLine)($line, '10')]))->toThrow(ValidationException::class)
        ->and(PurchaseOrder::withoutGlobalScopes(Tenancy::SCOPES)->count())->toBe(0);
});

it('closes the rest, and cancels only what nothing was ordered against', function () {
    $r = ($this->approved)([($this->ask)($this->bolt, '100')]);
    $line = ($this->lineOf)($r);
    $po = ($this->order)([($this->orderLine)($line, '40')]);
    $service = app(PurchaseRequisitionService::class);

    expect(fn () => ($this->do)(fn () => $service->cancel($r->fresh(), 'Not needed now', $this->store)))->toThrow(FieldRuleException::class, 'purchase order');

    ($this->do)(fn () => $service->close($r->fresh(), 'The rest is not needed', $this->store));
    expect($r->fresh()->state)->toBe('closed')->and(($this->open)($r))->toBe(['0.000'])
        ->and(fn () => ($this->order)([($this->orderLine)($line, '1')]))->toThrow(ValidationException::class)
        ->and(fn () => ($this->do)(fn () => app(ApprovalService::class)->submit($po->fresh(), $this->purchase)))->toThrow(ApprovalStateException::class, 'no longer open')
        ->and(fn () => ($this->do)(fn () => $service->close($r->fresh(), 'Again', $this->store)))->toThrow(FieldRuleException::class);

    $other = ($this->approved)([($this->ask)($this->nut, '10')]);
    ($this->do)(fn () => $service->cancel($other->fresh(), 'Found stock in the cupboard', $this->store));
    expect($other->fresh()->state)->toBe('cancelled');
});

it('suggests from the reorder list only what is not already asked for', function () {
    inCompany($this->acme, fn () => $this->bolt->locationParameters()->create(['location_id' => $this->ahd->id, 'minimum_stock' => '10', 'reorder_level' => '100', 'maximum_stock' => '300']));
    $suggest = fn () => ($this->do)(fn () => app(PurchaseRequisitionService::class)->suggest('reorder', $this->ahd->id, $this->store));

    expect($suggest())->toHaveCount(1)->and($suggest()[0]['quantity'])->toBe('300');

    $r = ($this->raise)([($this->ask)($this->bolt, '120')]);
    expect($suggest()[0]['quantity'])->toBe('300');   // a draft asks for nothing

    ($this->do)(fn () => app(ApprovalService::class)->submit($r->fresh(), $this->store));
    expect($suggest()[0]['quantity'])->toBe('180');
});

it('shows the screens to the right people only', function () {
    $r = ($this->approved)([($this->ask)($this->bolt, '100')]);

    Livewire::actingAs($this->bde)->test(PurchaseRequisitionList::class)->assertForbidden();
    Livewire::actingAs($this->purchase)->test(PurchaseRequisitionList::class)->set('status', 'to_order')->assertSee($r->requisition_number);
    Livewire::actingAs($this->purchase)->test(PurchaseRequisitionShow::class, ['purchaseRequisition' => $r->fresh()])->assertSee('Order these items')->assertSee('MS Hex Bolt M10');
    Livewire::actingAs($this->plant)->test(PurchaseRequisitionShow::class, ['purchaseRequisition' => $r->fresh()])->assertDontSee('Order these items');
    Livewire::actingAs($this->store)->test(PurchaseRequisitionForm::class)
        ->set('locationId', (string) $this->ahd->id)->set('purpose', 'Spares')->call('pickItem', 0, $this->bolt->id)->set('rows.0.quantity', '5')->call('save')->assertHasNoErrors();

    expect(PurchaseRequisition::withoutGlobalScopes(Tenancy::SCOPES)->count())->toBe(2);

    // the order form offers the open line of the branch and links the row
    Livewire::actingAs($this->purchase)->test(PurchaseOrderForm::class)
        ->set('locationId', (string) $this->ahd->id)->assertSee($r->requisition_number)
        ->call('addRequisitionLine', ($this->lineOf)($r)->id)->assertSet('rows.0.quantity', '100')->assertSet('rows.0.requisition_item_id', (string) ($this->lineOf)($r)->id)
        ->call('pickSupplier', $this->supplier->id)->set('rows.0.rate', '4')->call('save')->assertHasNoErrors();

    expect(($this->open)($r))->toBe(['0.000']);
});

<?php

use App\Modules\Analytics\Http\Livewire\TodayPanel;
use App\Modules\Analytics\Services\AnalyticsFilter;
use App\Modules\Analytics\Services\TodayBoard;
use App\Modules\Inventory\Http\Livewire\BatchList;
use App\Modules\Inventory\Models\Batch;
use App\Modules\Inventory\Services\InventoryDashboard;
use App\Modules\Inventory\Services\StockClassification;
use App\Modules\Inventory\Services\StockService;
use App\Modules\Maintenance\Http\Livewire\WorkOrderList;
use App\Modules\Maintenance\Models\MaintenanceOrder;
use App\Modules\Maintenance\Services\AssetService;
use App\Modules\Maintenance\Services\MaintenanceOrderService;
use App\Modules\Procurement\Models\PurchaseOrderItem;
use App\Modules\Procurement\Services\GrnService;
use App\Modules\Procurement\Services\PurchaseDashboard;
use App\Modules\Procurement\Services\PurchaseOrderService;
use App\Modules\Production\Http\Livewire\ProductionOrderList;
use App\Modules\Production\Models\ProductionOrder;
use App\Modules\Production\Services\BomService;
use App\Modules\Production\Services\ProductionDashboard;
use App\Modules\Production\Services\ProductionOrderService;
use App\Modules\Shared\Models\Scopes\Tenancy;
use App\Modules\Shared\Services\ApprovalService;
use App\Modules\Shared\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Livewire\Livewire;

/*
 * Module dashboards and the Today board. Hand-calculated; today is 12 Oct 2026, defaults: ABC 80 / 95 %, fast-moving = out ≥ 100 % of on hand in 90 days, expiry window 30 days.
 *
 * Inventory — Ahmedabad: steel 100 kg at ₹50, 40 kg issued → 60 kg, ₹3,000; bolts 1,000 at ₹4, 600 issued → 400, ₹1,600; resin batch R-1 (expires 20 Oct) 10 kg at ₹30 = ₹300
 *   and batch R-0 (received 20 Sep, expired 1 Oct) 5 kg at ₹30 = ₹150. Mumbai: washers 500 at ₹0.50 = ₹250. Total ₹5,300 in 4 items.
 *   ABC by value: steel (0 % before it) A, bolts (3,000 ÷ 5,300 = 56.6 %) A, resin (4,600 ÷ 5,300 = 86.8 %) B, washers (5,050 ÷ 5,300 = 95.3 %) C.
 *   Moving: bolts 600 out ≥ 400 on hand → fast; steel 40 out < 60 → slow; resin and washers nothing out → non-moving.
 *   Stock levels: steel at Ahmedabad reorder 80 (60 on hand → reorder), washers at Ahmedabad reorder 50 (none there → reorder and out of stock).
 *   Movement today: in 5,000 + 4,000 + 300 + 250 = ₹9,550; out 2,000 + 2,400 = ₹4,400; 20 Sep: in ₹150.
 * Purchase — bolts' standard cost ₹4. PO-1 Steel Traders 100 bolts at ₹5, due 5 Oct, nothing received (7 days late); PO-2 Slow Metals 50 bolts at ₹3 + 20 washers at ₹1, due today;
 *   PO-3 Steel Traders 10 bolts at ₹4, received in full (₹40); PO-4 waiting for approval. Ordered in October: 500 + 170 + 40 = ₹710 on 3 orders; by supplier Steel Traders ₹540, Slow Metals ₹170.
 *   Prices against standard: PO-1 +₹1 a bolt = +₹100 on the line; PO-2 −₹1 = −₹50; PO-3 at standard (not listed); washers have no standard cost (not listed).
 * Production — BOM: 100 bolts from 20 kg of steel. Order A, 500 bolts planned 1–5 Oct, still a draft: late by 7 days. Order B, 200 bolts: 40 kg issued (₹2,000), 180 good and 20 rejected
 *   reported, completed: yield 180 ÷ 200 = 90.00 %.
 */

beforeEach(function () {
    Carbon::setTestNow('2026-10-12 09:30:00');
    Notification::fake();

    $this->acme = makeCompany('ACME', ['state_code' => '24']);
    seedDefaults($this->acme);
    $this->ahd = makeLocation($this->acme, 'AHD', ['state_code' => '24']);
    $this->mum = makeLocation($this->acme, 'MUM', ['state_code' => '27']);

    $this->purchase = makeUser(['Purchase User'], [$this->acme]);
    $this->store = makeUser(['Inventory User'], [$this->acme]);
    $this->mumStore = makeUser(['Inventory User'], [$this->acme], [$this->mum]);
    $this->accounts = makeUser(['Accounts User'], [$this->acme]);
    $this->approver = makeUser(['Approver'], [$this->acme]);
    $this->pm = makeUser(['Production Manager'], [$this->acme]);
    $this->capa = makeUser(['CAPA Owner'], [$this->acme]);   // none of production, purchase or stock

    $make = fn (string $name, string $unit = 'NOS', array $inv = [], array $item = []) => makeItem($this->acme, $this->purchase, ['item' => ['name' => $name, 'base_unit_id' => (string) unitId($this->acme, $unit), ...$item], 'uoms' => [], 'inventory' => $inv], 'approved');
    $this->bolt = $make('Hex Bolt M10', 'NOS', [], ['standard_cost' => '4']);
    $this->steel = $make('Steel rod', 'KG');
    $this->resin = $make('Resin', 'KG', ['tracking' => 'batch', 'has_expiry' => true]);
    $this->washer = $make('Washer');

    $this->steelTraders = makeLedger($this->acme, $this->purchase, 'supplier', ['ledger' => ['name' => 'Steel Traders']], true, $this->accounts);
    $this->slowMetals = makeLedger($this->acme, $this->purchase, 'supplier', ['ledger' => ['name' => 'Slow Metals']], true, $this->accounts);

    $this->do = fn (callable $call) => inCompany($this->acme, $call);
    $this->as = function ($user) {
        $this->actingAs($user);
        app(TenantContext::class)->flush();

        return $user;
    };
    $this->stockIn = fn ($item, string $qty, string $cost, $loc = null, ?Batch $batch = null) => ($this->do)(fn () => app(StockService::class)->receive($item, ($loc ?? $this->ahd)->id, $qty, $cost, $batch, 'test', random_int(1, 1000000), 1));
    $this->stockOut = fn ($item, string $qty, $loc = null) => ($this->do)(fn () => app(StockService::class)->issue($item, ($loc ?? $this->ahd)->id, $qty, null, 'test', random_int(1, 1000000), 1));
    $this->batch = fn (string $no, string $expiry) => ($this->do)(function () use ($no, $expiry) {
        $b = new Batch;
        $b->forceFill(['company_id' => $this->acme->id, 'item_id' => $this->resin->id, 'batch_no' => $no, 'expiry_date' => $expiry, 'status' => 'active'])->save();

        return $b;
    });
    $this->levels = fn ($item, $loc, int $reorder, int $max) => DB::table('item_location_parameters')->insert(['company_id' => $this->acme->id, 'item_id' => $item->id, 'location_id' => $loc->id,
        'minimum_stock' => 0, 'reorder_level' => $reorder, 'maximum_stock' => $max, 'created_at' => now(), 'updated_at' => now()]);

    $this->inventoryScene = function () {
        Carbon::setTestNow('2026-09-20 10:00:00');
        ($this->stockIn)($this->resin, '5', '30', null, ($this->batch)('R-0', '2026-10-01'));
        Carbon::setTestNow('2026-10-12 09:30:00');
        ($this->stockIn)($this->steel, '100', '50');
        ($this->stockIn)($this->bolt, '1000', '4');
        ($this->stockIn)($this->resin, '10', '30', null, ($this->batch)('R-1', '2026-10-20'));
        ($this->stockIn)($this->washer, '500', '0.5', $this->mum);
        ($this->stockOut)($this->steel, '40');
        ($this->stockOut)($this->bolt, '600');
        ($this->levels)($this->steel, $this->ahd, 80, 150);
        ($this->levels)($this->washer, $this->ahd, 50, 200);
    };
    $this->inventory = fn ($user, ?int $branch = null) => ($this->do)(function () use ($user, $branch) {
        ($this->as)($user);

        return app(InventoryDashboard::class)->build($user, $branch);
    });

    $this->line = fn ($item, string $qty, string $rate) => ['item_id' => (string) $item->id, 'unit_id' => (string) $item->base_unit_id, 'quantity' => $qty, 'rate' => $rate];
    $this->newPo = fn ($supplier, array $items, array $over = []) => ($this->do)(fn () => app(PurchaseOrderService::class)->create(
        ['location_id' => (string) $this->ahd->id, 'supplier_ledger_id' => (string) $supplier->id, 'items' => $items, ...$over], $this->purchase,
    ));
    $this->po = fn ($supplier, array $items, array $over = []) => approveDocument($this->acme, ($this->newPo)($supplier, $items, $over), $this->purchase, $this->accounts);
    $this->purchaseScene = function () {
        $this->po1 = ($this->po)($this->steelTraders, [($this->line)($this->bolt, '100', '5')], ['po_date' => '2026-10-01', 'expected_date' => '2026-10-05']);
        $this->po2 = ($this->po)($this->slowMetals, [($this->line)($this->bolt, '50', '3'), ($this->line)($this->washer, '20', '1')], ['po_date' => '2026-10-10', 'expected_date' => '2026-10-12']);
        $po3 = ($this->po)($this->steelTraders, [($this->line)($this->bolt, '10', '4')], ['expected_date' => '2026-10-30']);
        $line = PurchaseOrderItem::withoutGlobalScopes(Tenancy::SCOPES)->where('purchase_order_id', $po3->id)->firstOrFail();
        $grn = ($this->do)(fn () => app(GrnService::class)->create($po3->fresh(), ['lines' => [$line->id => ['accepted' => '10', 'rejected' => '0', 'reject_reason' => '']]], $this->store));
        approveDocument($this->acme, $grn, $this->store, $this->accounts);
        $po4 = ($this->newPo)($this->slowMetals, [($this->line)($this->washer, '5', '1')], ['expected_date' => '2026-10-30']);
        ($this->do)(fn () => app(ApprovalService::class)->submit($po4, $this->purchase));
    };
    $this->purchases = fn ($user, string $range = 'this_month', ?int $branch = null) => ($this->do)(function () use ($user, $range, $branch) {
        ($this->as)($user);
        [$from, $to] = AnalyticsFilter::preset($range, CarbonImmutable::today());

        return app(PurchaseDashboard::class)->build($user, $from, $to, $branch);
    });

    $this->bom = function () {
        $bom = ($this->do)(function () {
            ($this->as)($this->pm);

            return app(BomService::class)->create(['code' => 'BOM-BOLT', 'item_id' => (string) $this->bolt->id, 'output_quantity' => '100', 'remarks' => '',
                'items' => [['item_id' => (string) $this->steel->id, 'quantity' => '20', 'scrap_percent' => '0']]], $this->pm);
        });

        return approveDocument($this->acme, $bom, $this->pm, $this->approver);
    };
    $this->productionScene = function () {
        $bom = ($this->bom)();
        $order = fn (string $qty, string $start, string $end) => ($this->do)(function () use ($bom, $qty, $start, $end) {
            ($this->as)($this->pm);

            return app(ProductionOrderService::class)->create(['location_id' => (string) $this->ahd->id, 'bom_id' => (string) $bom->id, 'planned_quantity' => $qty, 'planned_start' => $start, 'planned_end' => $end], $this->pm);
        });

        Carbon::setTestNow('2026-10-01 09:00:00');
        $this->late = $order('500', '2026-10-01', '2026-10-05');
        Carbon::setTestNow('2026-10-12 09:30:00');
        $this->done = $order('200', '2026-10-12', '2026-10-20');
        ($this->stockIn)($this->steel, '100', '50');

        ($this->do)(function () {
            ($this->as)($this->pm);
            $service = app(ProductionOrderService::class);
            $service->release($this->done, $this->pm);
            $component = $this->done->components()->firstOrFail();
            $service->issue($this->done->fresh(), $component->id, null, '40', 'issue-steel-1', $this->pm);
            $service->recordOutput($this->done->fresh(), ['good_quantity' => '180', 'rejected_quantity' => '20', 'reject_reason' => 'Thread damage'], 'output-1', $this->pm);
            $service->complete($this->done->fresh(), 'Twenty rejected for thread damage', $this->pm);
        });
    };
    $this->production = fn ($user, ?int $branch = null) => ($this->do)(function () use ($user, $branch) {
        ($this->as)($user);
        [$from, $to] = AnalyticsFilter::preset('this_month', CarbonImmutable::today());

        return app(ProductionDashboard::class)->build($user, $from, $to, $branch);
    });
    $this->tiles = fn ($user) => ($this->do)(function () use ($user) {
        ($this->as)($user);

        return collect(app(TodayBoard::class)->tiles($user))->keyBy('key');
    });
});

afterEach(fn () => Carbon::setTestNow());

// ---- classes of stock (pure) ---------------------------------------------------------------------------------------------------------

it('ranks items into ABC classes at the company lines, the item that crosses a line staying in the class above', function () {
    // 50 + 30 + 15 + 5 = 100: before each item 0 %, 50 %, 80 %, 95 %
    expect(StockClassification::abc([4 => '5', 1 => '50', 3 => '15', 2 => '30'], 80, 95))->toBe([1 => 'A', 2 => 'A', 3 => 'B', 4 => 'C'])
        ->and(StockClassification::abc([1 => '0', 2 => '0'], 80, 95))->toBe([1 => 'C', 2 => 'C'])   // nothing has value: nothing is A
        ->and(StockClassification::abc([1 => '50', 2 => '50'], 80, 60))->toBe([1 => 'A', 2 => 'A']);    // B below A means no class B
});

it('calls an item fast, slow or non-moving from what went out against what is on hand', function () {
    expect(StockClassification::fsn('400', '600', 100))->toBe('fast')
        ->and(StockClassification::fsn('10', '10', 100))->toBe('fast')     // exactly once over
        ->and(StockClassification::fsn('60', '40', 100))->toBe('slow')
        ->and(StockClassification::fsn('60', '40', 50))->toBe('fast')      // the company's line moved
        ->and(StockClassification::fsn('10', '0', 100))->toBe('non');
});

// ---- inventory dashboard --------------------------------------------------------------------------------------------------------------

it('shows stock value, reorder, expiry, classes, movement and branches as worked out by hand', function () {
    ($this->inventoryScene)();
    $d = ($this->inventory)($this->store);

    expect($d['cards'])->toMatchArray(['value' => '5300.00', 'items' => 4, 'to_reorder' => 2, 'out_of_stock' => 1, 'expiring' => 1, 'expired' => 1, 'exposure' => '450.00', 'window_days' => 30])
        ->and($d['classes']['abc'])->toMatchArray(['A' => ['label' => StockClassification::ABC['A'], 'items' => 2, 'value' => '4600.00'], 'B' => ['label' => StockClassification::ABC['B'], 'items' => 1, 'value' => '450.00'], 'C' => ['label' => StockClassification::ABC['C'], 'items' => 1, 'value' => '250.00']])
        ->and(array_map(fn ($c) => [$c['items'], $c['value']], $d['classes']['fsn']))->toBe(['fast' => [1, '1600.00'], 'slow' => [1, '3000.00'], 'non' => [2, '700.00']])
        ->and(array_column($d['top'], 'name'))->toBe(['Steel rod', 'Hex Bolt M10', 'Resin', 'Washer'])
        ->and($d['top'][0])->toMatchArray(['quantity' => '60.000', 'value' => '3000.00', 'abc' => 'A', 'fsn' => 'slow', 'unit' => 'KG'])
        ->and($d['branches'])->toBe([['label' => 'AHD Branch', 'value' => '5050.00'], ['label' => 'MUM Branch', 'value' => '250.00']])
        ->and(collect($d['expiry'])->keyBy('key')->map(fn ($b) => [$b['batches'], $b['value']])->all())->toMatchArray(['expired' => [1, '150.00'], 'd30' => [1, '300.00'], 'd60' => [0, '0.00'], 'none' => [0, '0.00']])
        ->and(end($d['movement']['labels']))->toBe('12 Oct')->and(end($d['movement']['in']))->toBe('9550.00')->and(end($d['movement']['out']))->toBe('4400.00')
        ->and($d['movement']['in'][array_search('20 Sep', $d['movement']['labels'], true)])->toBe('150.00')
        ->and(count($d['movement']['labels']))->toBe(InventoryDashboard::MOVEMENT_DAYS)
        ->and(array_column($d['reorder'], 'item_name'))->toEqualCanonicalizing(['Steel rod', 'Washer']);
});

it('shows a person only the branches they work in, and one branch when asked', function () {
    ($this->inventoryScene)();
    $mumbai = ($this->inventory)($this->mumStore);
    $onlyMum = ($this->inventory)($this->store, $this->mum->id);

    expect($mumbai['cards'])->toMatchArray(['value' => '250.00', 'items' => 1, 'to_reorder' => 0, 'out_of_stock' => 0, 'expiring' => 0, 'expired' => 0, 'exposure' => '0.00'])
        ->and($mumbai['classes']['abc']['A']['items'])->toBe(1)   // alone, the washers are the whole value
        ->and($mumbai['branches'])->toBe([['label' => 'MUM Branch', 'value' => '250.00']])
        ->and($onlyMum['cards'])->toMatchArray(['value' => '250.00', 'items' => 1, 'to_reorder' => 0, 'out_of_stock' => 0]);
});

it('opens the inventory dashboard for whoever sees stock, and no one else', function () {
    ($this->inventoryScene)();

    ($this->as)($this->store);
    $this->get('/inventory/dashboard')->assertOk()->assertSee('Inventory dashboard')->assertSee('₹5,300.00', false)->assertSeeHtml('data-stat="value"');
    ($this->as)($this->capa);
    $this->get('/inventory/dashboard')->assertForbidden();
});

it('lists the same expiring and expired batches the dashboard counts', function () {
    ($this->inventoryScene)();
    ($this->as)($this->store);
    $r0 = Batch::query()->where('batch_no', 'R-0')->value('id');
    $r1 = Batch::query()->where('batch_no', 'R-1')->value('id');

    Livewire::withQueryParams(['show' => 'expiring'])->test(BatchList::class)->assertSeeHtml('wire:key="b-'.$r1.'"')->assertDontSeeHtml('wire:key="b-'.$r0.'"');
    Livewire::withQueryParams(['show' => 'expired'])->test(BatchList::class)->assertSeeHtml('wire:key="b-'.$r0.'"')->assertDontSeeHtml('wire:key="b-'.$r1.'"');
});

// ---- purchase dashboard ---------------------------------------------------------------------------------------------------------------

it('shows what suppliers owe, what was ordered and received, and prices against standard cost', function () {
    ($this->purchaseScene)();
    $d = ($this->purchases)($this->purchase);

    expect($d['cards'])->toMatchArray(['overdue_lines' => 1, 'overdue_orders' => 1, 'due_today' => 2, 'open_orders' => 2, 'ordered_value' => '710.00', 'ordered_count' => 3, 'received_value' => '40.00', 'awaiting_approval' => 1])
        ->and($d['suppliers'])->toBe([['label' => 'Steel Traders', 'value' => '540.00'], ['label' => 'Slow Metals', 'value' => '170.00']])
        ->and($d['overdue'])->toHaveCount(1)->and($d['overdue'][0])->toMatchArray(['purchase_order_id' => $this->po1->id, 'item_name' => 'Hex Bolt M10', 'left' => '100.000', 'expected_date' => '2026-10-05', 'days_late' => 7])
        ->and(array_map(fn ($r) => [$r['purchase_order_id'], $r['price'], $r['standard'], $r['per_unit'], $r['difference']], $d['prices']))->toBe([
            [$this->po1->id, '5.00', '4.00', '1.00', '100.00'],
            [$this->po2->id, '3.00', '4.00', '-1.00', '-50.00'],
        ])
        ->and(end($d['trend']['labels']))->toBe('Oct 2026')->and(end($d['trend']['ordered']))->toBe('710.00')->and(end($d['trend']['received']))->toBe('40.00')
        ->and($d['trend']['labels'])->toHaveCount(PurchaseDashboard::TREND_MONTHS);
});

it('shows nothing of a branch the person does not work in, and opens only for purchase-order readers', function () {
    ($this->purchaseScene)();
    $mumbaiBuyer = makeUser(['Purchase User'], [$this->acme], [$this->mum]);
    $d = ($this->purchases)($mumbaiBuyer);

    expect($d['cards'])->toMatchArray(['overdue_lines' => 0, 'open_orders' => 0, 'ordered_value' => '0.00', 'received_value' => '0.00', 'awaiting_approval' => 0])->and($d['prices'])->toBe([]);

    ($this->as)($this->purchase);
    $this->get('/procurement/dashboard')->assertOk()->assertSee('Purchase dashboard')->assertSeeHtml('data-testid="overdue-lines"')->assertSee($this->po1->po_number);
    ($this->as)($this->pm);
    $this->get('/procurement/dashboard')->assertForbidden();
});

// ---- production dashboard -------------------------------------------------------------------------------------------------------------

it('shows open, late and completed orders, material issued and the yield of each item', function () {
    ($this->productionScene)();
    $d = ($this->production)($this->pm);

    expect($d['cards'])->toBe(['open' => 1, 'late' => 1, 'completed' => 1, 'reports' => 1, 'with_rejects' => 1, 'material_value' => '2000.00'])
        ->and(collect($d['states'])->pluck('value', 'key')->all())->toBe(['draft' => 1, 'released' => 0, 'in_progress' => 0, 'completed' => 1, 'cancelled' => 0])
        ->and($d['yields'])->toBe([['item_id' => $this->bolt->id, 'item' => 'Hex Bolt M10', 'unit' => 'NOS', 'good' => '180.000', 'rejected' => '20.000', 'yield' => '90.00']])
        ->and($d['late'])->toHaveCount(1)->and($d['late'][0])->toMatchArray(['id' => $this->late->id, 'planned_end' => '2026-10-05', 'days_late' => 7, 'state' => 'Draft', 'still_to_make' => '500.000'])
        ->and(end($d['trend']['released']))->toBe(1)->and(end($d['trend']['completed']))->toBe(1)
        ->and($d['deliveries'])->toBeNull();   // the Production Manager does not see sales orders
});

it('lists upcoming deliveries of items the company makes beside stock and what is being made', function () {
    ($this->productionScene)();
    makeStandardRate($this->acme, $this->bolt, $this->ahd, '12');
    $bde = makeUser(['BDE / Field Salesperson'], [$this->acme], [$this->ahd]);
    $customer = makeCustomer($this->acme, 'Shree Ganesh Industries', ['credit_limit' => '5000000', 'credit_days' => '30']);
    $deal = approveDocument($this->acme, makeDeal($this->acme, $bde, makeLead($this->acme, $bde, $this->ahd, [], [lineRow($this->bolt, '30', '')]), ['customer_ledger_id' => (string) $customer->id]), $bde, $this->approver);
    $order = makeSalesOrder($this->acme, $bde, $deal, $customer, ['delivery_date' => '2026-10-20'], null, 'approved', $this->approver);
    $admin = makeUser(['Company Admin'], [$this->acme]);

    $d = ($this->production)($admin);

    expect($d['deliveries'])->toHaveCount(1)->and($d['deliveries'][0])->toMatchArray(['order_id' => $order->id, 'item' => 'Hex Bolt M10', 'quantity' => '30.000', 'unit' => 'NOS',
        'delivery_date' => '2026-10-20', 'on_hand' => '180.000', 'still_to_make' => '500.000']);
});

it('filters the order list to exactly the late orders the dashboard counts, and opens only for production', function () {
    ($this->productionScene)();
    ($this->as)($this->pm);

    Livewire::withQueryParams(['state' => 'late'])->test(ProductionOrderList::class)->assertSeeHtml('wire:key="mo-'.$this->late->id.'"')->assertDontSeeHtml('wire:key="mo-'.$this->done->id.'"');
    expect(ProductionOrder::query()->late(now())->pluck('id')->all())->toBe([$this->late->id])
        ->and($this->late->fresh()->isLate())->toBeTrue()->and($this->done->fresh()->isLate())->toBeFalse();

    $this->get('/production/dashboard')->assertOk()->assertSee('Production dashboard')->assertSee($this->late->order_number)->assertSee('90.00 %');
    ($this->as)($this->capa);
    $this->get('/production/dashboard')->assertForbidden();
});

it('filters maintenance work orders past their due date', function () {
    $mm = makeUser(['Maintenance Manager'], [$this->acme]);
    [$late, $onTime] = ($this->do)(function () use ($mm) {
        ($this->as)($mm);
        $asset = app(AssetService::class)->create(['code' => 'PRESS-01', 'name' => 'Hydraulic press', 'location_id' => (string) $this->ahd->id, 'category' => 'machine', 'make_model' => '', 'serial_no' => '',
            'installed_on' => '2020-03-01', 'criticality' => 'high', 'cost_center_id' => '', 'remarks' => ''], $mm);
        $make = fn (string $due) => app(MaintenanceOrderService::class)->create(['asset_id' => (string) $asset->id, 'type' => 'corrective', 'priority' => 'normal', 'title' => 'Replace the worn seal', 'due_on' => $due], $mm);

        return [$make('2026-10-15'), $make('2026-10-20')];
    });
    DB::table('maintenance_orders')->where('id', $late->id)->update(['due_on' => '2026-10-05']);   // it was due a week ago

    ($this->as)($mm);
    expect(MaintenanceOrder::query()->late(now())->pluck('id')->all())->toBe([$late->id]);
    Livewire::withQueryParams(['state' => 'late'])->test(WorkOrderList::class)->assertSeeHtml('wire:key="wo-'.$late->id.'"')->assertDontSeeHtml('wire:key="wo-'.$onTime->id.'"');
});

// ---- Today board ----------------------------------------------------------------------------------------------------------------------

it('gives each person only the tiles whose lists they may open, each counting what its list shows', function () {
    ($this->inventoryScene)();
    ($this->purchaseScene)();
    ($this->productionScene)();

    $pm = ($this->tiles)($this->pm);
    $buyer = ($this->tiles)($this->purchase);
    $capa = ($this->tiles)($this->capa);

    expect($pm->keys()->all())->toContain('approvals', 'production_late', 'maintenance_late', 'job_work_late', 'expiring', 'expired', 'inspections_failed', 'tasks_late')
        ->and($pm->has('inward_late'))->toBeFalse()->and($pm->has('reorder'))->toBeFalse()->and($pm->has('followups_late'))->toBeFalse()
        ->and($pm['production_late'])->toMatchArray(['count' => 1, 'tone' => 'danger', 'url' => route('production.orders.index', ['state' => 'late'])])
        ->and($pm['expiring']['count'])->toBe(1)->and($pm['expired']['count'])->toBe(1)->and($pm['expiring']['label'])->toBe('Batches expiring within 30 days')
        // steel is back above its reorder level once production's 100 kg arrived (60 + 100 − 40 = 120 > 80): only the washers are left to reorder
        ->and($buyer['inward_late'])->toMatchArray(['count' => 1, 'hint' => '1 order'])->and($buyer['reorder']['count'])->toBe(1)
        ->and($buyer->has('production_late'))->toBeFalse()
        ->and($capa->keys()->all())->toBe(['approvals']);   // everyone has an approval queue
});

it('says what waits in the approval queue', function () {
    ($this->purchaseScene)();   // PO-4 waits for an Accounts user

    $tile = ($this->tiles)($this->accounts)['approvals'];

    expect($tile['count'])->toBe(1)->and($tile['hint'])->toBe('1 × Purchase Order');
});

it('puts the Today board on the home page and keeps the notifications in step', function () {
    // a stored notification whose link points off-site (Notification::fake() is on, so the row is written as the database channel would)
    DB::table('notifications')->insert(['id' => (string) Str::uuid(), 'type' => 'test', 'notifiable_type' => 'user', 'notifiable_id' => $this->pm->id,
        'data' => json_encode(['message' => 'Order MO/1 is ready', 'url' => 'https://elsewhere.example/steal']), 'read_at' => null, 'created_at' => now(), 'updated_at' => now()]);
    $id = (string) DB::table('notifications')->where('notifiable_id', $this->pm->id)->value('id');

    ($this->as)($this->pm);
    $this->get('/dashboard')->assertOk()->assertSeeHtml('data-testid="today-board"')->assertSeeHtml('data-tile="production_late"')->assertSee('Order MO/1 is ready');

    Livewire::test(TodayPanel::class)->call('readNotification', $id)->assertNoRedirect()->assertDispatched('notifications-read');   // an outside link is never followed
    expect($this->pm->fresh()->unreadNotifications()->count())->toBe(0);

    DB::table('notifications')->where('id', $id)->update(['read_at' => null, 'data' => json_encode(['message' => 'Go', 'url' => '/production/orders'])]);
    Livewire::test(TodayPanel::class)->call('readNotification', $id)->assertRedirect('/production/orders');

    DB::table('notifications')->where('id', $id)->update(['read_at' => null]);
    Livewire::test(TodayPanel::class)->call('markAllRead')->assertDispatched('notifications-read');
    expect($this->pm->fresh()->unreadNotifications()->count())->toBe(0);
});

it('adds the three dashboards to the menu for the people who may open them', function () {
    ($this->as)($this->pm);
    $this->get('/dashboard')->assertSee('Production dashboard')->assertSee('Inventory dashboard')->assertDontSee('Purchase dashboard');
    ($this->as)($this->purchase);
    $this->get('/dashboard')->assertSee('Purchase dashboard')->assertDontSee('Production dashboard');
});

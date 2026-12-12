<?php

use App\Modules\Inventory\Services\StockAging;
use App\Modules\Inventory\Services\StockService;
use App\Modules\Procurement\Models\PurchaseOrderItem;
use App\Modules\Procurement\Services\GrnService;
use App\Modules\Procurement\Services\PurchaseOrderService;
use App\Modules\Production\Http\Livewire\BomShow;
use App\Modules\Production\Http\Livewire\MaterialPlan;
use App\Modules\Production\Models\Bom;
use App\Modules\Production\Services\BomCosting;
use App\Modules\Production\Services\BomService;
use App\Modules\Production\Services\ProductionOrderService;
use App\Modules\Reports\Services\ReportCatalog;
use App\Modules\Reports\Support\ReportInput;
use App\Modules\Shared\Models\Scopes\Tenancy;
use App\Modules\Shared\Services\NavigationMenu;
use App\Modules\Shared\Tenancy\TenantContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

/*
 * The planning and analysis reports: stock aging, stock movement, purchase rates, scrap, the bill of materials cost sheet, the material shortage report and the material plan screen.
 * Hand-calculated (today is 12 Oct 2026):
 *  Steel: 100 kg received on 12 Jul at ₹50 and 40 kg on 2 Oct at ₹60 → 140 kg worth ₹7,400; 70 kg scrapped on 12 Oct leaves 70 kg worth ₹3,700 (average ₹52.857…).
 *  First in, first out: the 70 kg on hand are the 40 kg of 2 Oct (10 days old, 40 × 52.857… = ₹2,114.29) and 30 kg of 12 Jul (92 days old, the rest: ₹1,585.71).
 *  A bolt costs ₹4 (100 Nos), ₹4.50 (1 box of 100 at ₹450) and ₹5 (100 Nos): 300 Nos for ₹1,350 → average ₹4.50, lowest ₹4, highest ₹5, latest ₹5, up 11.1 % on the one before.
 *  BOM-BOLT (100 bolts: 20 kg steel + 5 %, 2.5 kg zinc): steel 21 kg at the stock's ₹50 = ₹1,050 and zinc 2.5 kg at its standard cost of ₹80 = ₹200 → ₹1,250, ₹12.50 a bolt.
 *  BOM-PACK (10 packs: 100 bolts + 10 cartons at ₹2): 100 bolts are rolled up from BOM-BOLT (₹1,250) and cartons are ₹20 → ₹1,270, ₹127 a pack.
 */

beforeEach(function () {
    Carbon::setTestNow('2026-10-12 09:30:00');
    Notification::fake();

    $this->acme = makeCompany('ACME');
    seedDefaults($this->acme);
    $this->ahd = makeLocation($this->acme, 'AHD');
    $this->mum = makeLocation($this->acme, 'MUM');

    $this->admin = makeUser(['Company Admin'], [$this->acme]);
    $this->pm = makeUser(['Production Manager'], [$this->acme]);
    $this->operator = makeUser(['Production Operator'], [$this->acme]);
    $this->store = makeUser(['Inventory User'], [$this->acme]);
    $this->purchase = makeUser(['Purchase User'], [$this->acme]);
    $this->accounts = makeUser(['Accounts User'], [$this->acme]);
    $this->approver = makeUser(['Approver'], [$this->acme]);
    $this->bde = makeUser(['BDE / Field Salesperson'], [$this->acme]);

    $make = fn (string $name, string $unit = 'NOS', array $item = []) => makeItem($this->acme, $this->purchase, ['item' => ['name' => $name, 'base_unit_id' => (string) unitId($this->acme, $unit), ...$item], 'uoms' => [], 'inventory' => []], 'approved');
    $this->steel = $make('Steel rod', 'KG');
    $this->zinc = $make('Zinc', 'KG', ['standard_cost' => '80']);
    $this->carton = $make('Carton', 'NOS', ['standard_cost' => '2']);
    $this->boltItem = $make('Hex Bolt M10', 'NOS', ['standard_cost' => '12']);
    $this->pack = $make('Bolt pack of 10');
    $this->bought = makeItem($this->acme, $this->purchase, ['item' => ['name' => 'Bolt (bought)', 'standard_cost' => '4']], 'approved');   // 1 Box = 100 Nos
    $this->supplier = makeLedger($this->acme, $this->purchase, 'supplier', ['ledger' => ['name' => 'Steel Traders', 'lead_time_days' => '7']], true, $this->accounts);

    $this->do = fn (callable $call) => inCompany($this->acme, $call);
    $this->as = function ($user) {
        $this->actingAs($user);
        app(TenantContext::class)->flush();

        return $user;
    };
    $this->at = fn (string $moment, callable $call) => Carbon::withTestNow($moment, $call);
    $this->receive = fn ($item, string $qty, string $cost, string $moment, int $line) => ($this->at)($moment, fn () => ($this->do)(fn () => app(StockService::class)->receive($item, $this->ahd->id, $qty, $cost, null, 'test', 1, $line)));
    $this->rows = fn (string $key, $user, array $raw = []) => ($this->do)(function () use ($key, $user, $raw) {
        ($this->as)($user);
        $report = app(ReportCatalog::class)->find($key);

        return collect(iterator_to_array($report->rows(ReportInput::resolve($report, $raw, $user), $user), false));
    });

    // a bill of materials, approved
    $this->bill = fn (string $code, $finished, array $lines, string $out = '100') => approveDocument($this->acme, ($this->do)(function () use ($code, $finished, $lines, $out) {
        ($this->as)($this->pm);

        return app(BomService::class)->create(['code' => $code, 'item_id' => (string) $finished->id, 'output_quantity' => $out, 'remarks' => '', 'items' => $lines], $this->pm);
    }), $this->pm, $this->approver);
    $this->line = fn ($item, string $qty, string $scrap = '0') => ['item_id' => (string) $item->id, 'quantity' => $qty, 'scrap_percent' => $scrap];
    $this->boltBom = fn () => ($this->bill)('BOM-BOLT', $this->boltItem, [($this->line)($this->steel, '20', '5'), ($this->line)($this->zinc, '2.5')]);
    $this->packBom = fn () => ($this->bill)('BOM-PACK', $this->pack, [($this->line)($this->boltItem, '100'), ($this->line)($this->carton, '10')], '10');

    // a purchase order, approved, and a receipt
    $this->po = fn (string $unit, string $qty, string $rate, string $date, array $over = []) => approveDocument($this->acme, ($this->do)(fn () => app(PurchaseOrderService::class)->create([
        'location_id' => (string) $this->ahd->id, 'supplier_ledger_id' => (string) $this->supplier->id, 'po_date' => $date, 'expected_date' => '2026-10-31',
        'items' => [['item_id' => (string) $this->bought->id, 'unit_id' => (string) unitId($this->acme, $unit), 'quantity' => $qty, 'rate' => $rate]], ...$over,
    ], $this->purchase)), $this->purchase, $this->accounts);
});

afterEach(fn () => Carbon::setTestNow());

// ---- stock aging -----------------------------------------------------------------------------------------------------------------------

it('ages stock first in first out, valued so that it adds up to the stock valuation', function () {
    ($this->receive)($this->steel, '100', '50', '2026-07-12 10:00:00', 1);
    ($this->receive)($this->steel, '40', '60', '2026-10-02 10:00:00', 2);
    ($this->do)(fn () => app(StockService::class)->scrap($this->steel->fresh(), $this->ahd->id, '70', null, 'Damaged in the flood', $this->store));

    $rows = ($this->do)(function () {
        ($this->as)($this->store);

        return app(StockAging::class)->onHand();
    });

    expect($rows)->toHaveCount(1)->and($rows[0])->toMatchArray(['item_name' => 'Steel rod', 'unit' => 'KG', 'quantity' => '70.000', 'value' => '3700.00', 'oldest_days' => 92])
        ->and($rows[0]['buckets']['d30'])->toBe(['quantity' => '40.000', 'value' => '2114.29'])
        ->and($rows[0]['buckets']['d180'])->toBe(['quantity' => '30.000', 'value' => '1585.71'])
        ->and($rows[0]['buckets']['d60'])->toBe(['quantity' => '0.000', 'value' => '0.00'])
        // every pool's buckets add up to its balance exactly
        ->and((string) DB::table('stock_balances')->sum('value'))->toBe('3700.00');

    $report = collect(($this->rows)('inventory-aging', $this->store));
    expect($report)->toHaveCount(1)->and($report[0])->toMatchArray(['item_name' => 'Steel rod', 'quantity' => '70', 'd30' => '2114.29', 'd180' => '1585.71', 'value' => '3700.00', 'oldest_days' => 92]);
});

it('puts stock that is all recent in the first band, and stock never booked in the oldest', function () {
    ($this->receive)($this->zinc, '10', '80', '2026-10-12 08:00:00', 1);

    $rows = ($this->do)(function () {
        ($this->as)($this->store);

        return app(StockAging::class)->onHand();
    });

    expect($rows[0]['buckets']['d30'])->toBe(['quantity' => '10.000', 'value' => '800.00'])->and($rows[0]['oldest_days'])->toBe(0);

    // stock with no arrival on record (the ledger rows are gone) has an unknown age and is shown as the oldest, never dropped
    DB::table('stock_movements')->where('item_id', $this->zinc->id)->delete();
    $orphan = ($this->do)(function () {
        ($this->as)($this->store);

        return app(StockAging::class)->onHand();
    });

    expect($orphan[0]['buckets']['d181'])->toBe(['quantity' => '10.000', 'value' => '800.00'])->and($orphan[0]['buckets']['d30']['quantity'])->toBe('0.000');
});

// ---- stock movement analysis --------------------------------------------------------------------------------------------------------

it('analyses stock movement: opening, what came in and went out, closing', function () {
    ($this->receive)($this->steel, '100', '50', '2026-07-12 10:00:00', 1);
    ($this->receive)($this->steel, '40', '60', '2026-10-02 10:00:00', 2);
    ($this->do)(fn () => app(StockService::class)->scrap($this->steel->fresh(), $this->ahd->id, '70', null, 'Damaged in the flood', $this->store));

    $october = ($this->rows)('stock-movement-analysis', $this->store, ['from' => '2026-10-01', 'to' => '2026-10-31']);
    $summer = ($this->rows)('stock-movement-analysis', $this->store, ['from' => '2026-07-01', 'to' => '2026-07-31']);
    $quiet = ($this->rows)('stock-movement-analysis', $this->store, ['from' => '2026-08-01', 'to' => '2026-08-31']);

    expect($october)->toHaveCount(1)->and($october[0])->toMatchArray(['item_name' => 'Steel rod', 'branch' => 'AHD Branch', 'opening' => '100', 'received' => '40', 'scrapped' => '70', 'issued' => '0', 'closing' => '70'])
        ->and($summer[0])->toMatchArray(['opening' => '0', 'received' => '100', 'closing' => '100'])
        // nothing moved in August but 100 kg were held the whole month: it is still listed, with the same opening and closing
        ->and($quiet[0])->toMatchArray(['opening' => '100', 'received' => '0', 'closing' => '100']);
});

// ---- purchase rate analysis ----------------------------------------------------------------------------------------------------------

it('compares what an item cost from a supplier, per base unit', function () {
    ($this->po)('NOS', '100', '4', '2026-10-01');
    ($this->po)('BOX', '1', '450', '2026-10-05');        // one box of 100 at ₹450 is ₹4.50 a piece
    ($this->po)('NOS', '100', '5', '2026-10-09');

    $rows = ($this->rows)('purchase-rate-analysis', $this->purchase, ['from' => '2026-10-01', 'to' => '2026-10-31']);

    expect($rows)->toHaveCount(1)->and($rows[0])->toMatchArray(['item_name' => 'Bolt (bought)', 'supplier_name' => 'Steel Traders', 'orders' => 3, 'quantity' => '300', 'unit' => 'NOS',
        'lowest' => '4.00', 'highest' => '5.00', 'average' => '4.50', 'latest' => '5.00', 'latest_date' => '2026-10-09', 'change_percent' => '11.1']);

    // only the first two orders: the latest rate is the box price and it rose 12.5 % from the one before
    $early = ($this->rows)('purchase-rate-analysis', $this->purchase, ['from' => '2026-10-01', 'to' => '2026-10-05']);
    expect($early[0])->toMatchArray(['orders' => 2, 'latest' => '4.50', 'change_percent' => '12.5']);
});

// ---- scrap analysis ------------------------------------------------------------------------------------------------------------------

it('analyses scrap by where it was lost: from stock, in production and on receipt', function () {
    ($this->receive)($this->steel, '100', '50', '2026-10-01 10:00:00', 1);
    ($this->do)(fn () => app(StockService::class)->scrap($this->steel->fresh(), $this->ahd->id, '10', null, 'Damaged in the flood', $this->store));
    ($this->do)(fn () => app(StockService::class)->scrap($this->steel->fresh(), $this->ahd->id, '5', null, 'damaged in the flood ', $this->store));   // the same reason, written differently

    // a production reject: 5 units at the material cost of ₹13.0208 each
    $bom = ($this->boltBom)();
    $order = ($this->do)(function () use ($bom) {
        ($this->as)($this->pm);

        return app(ProductionOrderService::class)->create(['location_id' => (string) $this->ahd->id, 'bom_id' => (string) $bom->id, 'planned_quantity' => '100', 'planned_start' => '2026-10-12', 'planned_end' => '2026-10-16'], $this->pm);
    });
    DB::table('production_outputs')->insert(['company_id' => $this->acme->id, 'production_order_id' => $order->id, 'good_quantity' => 0, 'rejected_quantity' => 5, 'reject_reason' => 'Cracked', 'unit_cost' => '13.0208',
        'entry_key' => 'reject-0001', 'recorded_by' => $this->pm->id, 'recorded_at' => '2026-10-10 11:00:00', 'created_at' => now(), 'updated_at' => now()]);

    // a rejection on receipt: 5 of 100 at ₹4.50
    $po = ($this->po)('NOS', '100', '4.5', '2026-10-05');
    $line = PurchaseOrderItem::withoutGlobalScopes(Tenancy::SCOPES)->where('purchase_order_id', $po->id)->firstOrFail();
    $grn = ($this->do)(fn () => app(GrnService::class)->create($po->fresh(), ['lines' => [$line->id => ['accepted' => '95', 'rejected' => '5', 'reject_reason' => 'Rusted threads']]], $this->store));
    approveDocument($this->acme, $grn, $this->store, $this->accounts);

    $all = ($this->rows)('scrap-analysis', $this->store, ['from' => '2026-10-01', 'to' => '2026-10-31']);
    $byOrigin = $all->keyBy('origin_label');

    expect($all)->toHaveCount(3)
        ->and($byOrigin['Scrapped from stock'])->toMatchArray(['item_name' => 'Steel rod', 'entries' => 2, 'quantity' => '15', 'value' => '750.00', 'unit' => 'KG'])
        ->and($byOrigin['Rejected in production'])->toMatchArray(['item_name' => 'Hex Bolt M10', 'entries' => 1, 'quantity' => '5', 'value' => '65.10', 'reason' => 'Cracked'])
        ->and($byOrigin['Rejected on receipt'])->toMatchArray(['item_name' => 'Bolt (bought)', 'entries' => 1, 'quantity' => '5', 'value' => '22.50', 'reason' => 'Rusted threads'])
        ->and($all->pluck('origin_label')->all())->toBe(['Scrapped from stock', 'Rejected in production', 'Rejected on receipt']);   // biggest value first

    expect(($this->rows)('scrap-analysis', $this->store, ['from' => '2026-10-01', 'to' => '2026-10-31', 'choice' => 'production']))->toHaveCount(1)
        ->and(($this->rows)('scrap-analysis', $this->store, ['from' => '2026-11-01', 'to' => '2026-11-30']))->toHaveCount(0);
});

// ---- the bill of materials cost sheet --------------------------------------------------------------------------------------------------

it('costs a bill from the stock’s average, the standard cost, and the bills of its sub-assemblies', function () {
    ($this->receive)($this->steel, '100', '50', '2026-10-01 10:00:00', 1);
    $bolt = ($this->boltBom)();
    $pack = ($this->packBom)();

    $costing = app(BomCosting::class);
    $sheet = ($this->do)(function () use ($costing, $bolt) {
        ($this->as)($this->pm);

        return $costing->sheet($bolt);
    });

    expect($sheet)->toMatchArray(['output' => '100.000', 'total' => '1250.00', 'missing' => 0, 'complete' => true, 'per_unit' => '12.5000', 'standard_cost' => '12.0000', 'variance_percent' => '4.2'])
        ->and($sheet['lines'][0])->toMatchArray(['item_name' => 'Steel rod', 'quantity' => '21.000', 'unit_cost' => '50.0000', 'amount' => '1050.00', 'source' => 'moving_average', 'depth' => 0, 'made' => false])
        ->and($sheet['lines'][1])->toMatchArray(['item_name' => 'Zinc', 'quantity' => '2.500', 'unit_cost' => '80.0000', 'amount' => '200.00', 'source' => 'standard']);

    $packSheet = ($this->do)(function () use ($costing, $pack) {
        ($this->as)($this->pm);

        return $costing->sheet($pack);
    });

    expect($packSheet)->toMatchArray(['output' => '10.000', 'total' => '1270.00', 'per_unit' => '127.0000', 'complete' => true])
        ->and(collect($packSheet['lines'])->pluck('item_name')->all())->toBe(['Hex Bolt M10', 'Steel rod', 'Zinc', 'Carton'])   // the sub-assembly, then what it takes, then the carton
        ->and($packSheet['lines'][0])->toMatchArray(['made' => true, 'depth' => 0, 'amount' => '1250.00', 'source' => 'bill'])
        ->and($packSheet['lines'][1]['depth'])->toBe(1);
});

it('says a bill is incomplete when a component has no cost, and never counts it as zero', function () {
    $noCost = ($this->bill)('BOM-RAW', $this->pack, [($this->line)($this->steel, '10'), ($this->line)($this->carton, '10')], '10');   // no steel stock, no standard cost on steel

    $sheet = ($this->do)(function () use ($noCost) {
        ($this->as)($this->pm);

        return app(BomCosting::class)->sheet($noCost);
    });

    expect($sheet)->toMatchArray(['total' => '20.00', 'missing' => 1, 'complete' => false, 'variance_percent' => null])
        ->and($sheet['lines'][0])->toMatchArray(['item_name' => 'Steel rod', 'unit_cost' => null, 'amount' => null, 'source' => 'none', 'complete' => false]);

    $rows = ($this->rows)('bom-cost-sheet', $this->pm);
    expect($rows)->toHaveCount(1)->and($rows[0])->toMatchArray(['code' => 'BOM-RAW', 'state' => '1 without a cost']);
});

it('keeps the cost of a bill to those who may see costs', function () {
    ($this->receive)($this->steel, '100', '50', '2026-10-01 10:00:00', 1);
    $bom = ($this->boltBom)();

    // the operator may see the bill but not what it costs
    expect($this->operator->can('bom.view'))->toBeTrue()->and($this->operator->can('bom.view_cost'))->toBeFalse()->and($this->pm->can('bom.view_cost'))->toBeTrue()->and($this->bde->can('bom.view_cost'))->toBeFalse();

    $catalog = app(ReportCatalog::class);
    expect($catalog->find('bom-cost-sheet')->canRun($this->pm))->toBeTrue()->and($catalog->find('bom-cost-sheet')->canRun($this->operator))->toBeFalse();

    Livewire::actingAs($this->pm)->test(BomShow::class, ['bom' => $bom])->assertOk()->assertSee('Cost sheet')->assertSee('1,250.00')->assertSee('12.50');
    Livewire::actingAs($this->operator)->test(BomShow::class, ['bom' => $bom])->assertOk()->assertDontSee('Cost sheet')->assertDontSee('1,250.00');
});

// ---- the material shortage report and the plan screen ------------------------------------------------------------------------------------

it('lists the material shortage as a report and shows the plan to those who may see orders and stock', function () {
    $bom = ($this->boltBom)();
    ($this->do)(function () use ($bom) {
        ($this->as)($this->pm);
        app(ProductionOrderService::class)->create(['location_id' => (string) $this->ahd->id, 'bom_id' => (string) $bom->id, 'planned_quantity' => '500', 'planned_start' => '2026-10-12', 'planned_end' => '2026-10-16'], $this->pm);
    });
    ($this->receive)($this->steel, '60', '50', '2026-10-01 10:00:00', 1);

    $short = ($this->rows)('material-shortage', $this->pm);
    $all = ($this->rows)('material-shortage', $this->pm, ['choice' => 'all']);

    // 500 bolts need 105 kg steel and 12.5 kg zinc; 60 kg steel is on hand, no zinc
    expect($short)->toHaveCount(2)->and($short->firstWhere('item_name', 'Steel rod'))->toMatchArray(['required' => '105', 'on_hand' => '60', 'shortage' => '45', 'action_label' => 'Buy'])
        ->and($short->firstWhere('item_name', 'Zinc'))->toMatchArray(['required' => '12.5', 'shortage' => '12.5']);

    $catalog = app(ReportCatalog::class);
    expect($all)->toHaveCount(2)->and($catalog->find('material-shortage')->canRun($this->pm))->toBeTrue()
        ->and($catalog->find('material-shortage')->canRun($this->purchase))->toBeFalse()   // purchasing sees no production orders
        ->and($catalog->find('material-shortage')->canRun($this->bde))->toBeFalse();

    Livewire::actingAs($this->pm)->test(MaterialPlan::class)->assertOk()->assertSee('Steel rod')->assertSee('Zinc')->assertSee('Buy')
        ->set('scope', 'what_if')->assertSee('Type what you would make')
        ->set('whatIf.0.item_id', (string) $this->boltItem->id)->set('whatIf.0.location_id', (string) $this->ahd->id)->set('whatIf.0.quantity', '800')->assertSee('Steel rod');   // 500 bolts are already being made, so 300 more are short
    Livewire::actingAs($this->pm)->test(MaterialPlan::class)->set('scope', 'what_if')->set('whatIf.0.item_id', '999999')->set('whatIf.0.quantity', '3')->assertSee('Row 1: choose an item that has an approved bill');
    Livewire::actingAs($this->bde)->test(MaterialPlan::class)->assertForbidden();
    Livewire::actingAs($this->purchase)->test(MaterialPlan::class)->assertForbidden();
});

it('has every new report and page on the menu for the right people', function () {
    $catalog = app(ReportCatalog::class);

    foreach (['stock-movement-analysis', 'inventory-aging', 'purchase-rate-analysis', 'vendor-performance', 'material-shortage', 'scrap-analysis', 'bom-cost-sheet'] as $key) {
        expect($catalog->find($key))->not->toBeNull($key)->and($catalog->find($key)->canRun($this->admin))->toBeTrue($key)->and($catalog->find($key)->canRun($this->bde))->toBeFalse($key);
    }

    $menu = fn ($user) => collect(app(NavigationMenu::class)->for($user))->flatMap(fn ($s) => collect($s['items'])->pluck('label'))->all();

    expect($menu($this->pm))->toContain('Material plan')->and($menu($this->purchase))->toContain('Vendor performance')->not->toContain('Material plan')
        ->and($menu($this->bde))->not->toContain('Material plan')->not->toContain('Vendor performance');
});

it('never reads another company’s stock into the plan or the aging', function () {
    $globex = makeCompany('GLOBEX');
    seedDefaults($globex);
    makeLocation($globex, 'GLB');
    $outsider = makeUser(['Production Manager'], [$globex]);

    ($this->receive)($this->steel, '60', '50', '2026-10-01 10:00:00', 1);

    $aging = inCompany($globex, function () use ($outsider) {
        $this->actingAs($outsider);
        app(TenantContext::class)->flush();

        return app(StockAging::class)->onHand();
    });

    expect($aging)->toBe([]);
});

<?php

use App\Modules\Inventory\Models\Batch;
use App\Modules\Inventory\Services\StockService;
use App\Modules\Procurement\Services\PurchaseOrderService;
use App\Modules\Production\Models\Bom;
use App\Modules\Production\Services\BomService;
use App\Modules\Production\Services\MaterialPlanner;
use App\Modules\Production\Services\ProductionOrderService;
use App\Modules\Shared\Tenancy\TenantContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/*
 * Material requirements planning. Hand-calculated (today is 12 Oct 2026):
 *  BOM-BOLT makes 100 Nos from 20 kg steel (5% wastage) and 2.5 kg zinc. An order for 500 Nos requires steel 20 × 1.05 × 5 = 105 kg and zinc 2.5 × 5 = 12.5 kg.
 *  Steel: 60 kg on hand at ₹50 and 20 kg due on an approved purchase order → shortage 105 − 60 − 20 = 25 kg, which an order today buys for 25 × ₹50 = ₹1,250.
 *  BOM-PACK makes 10 packs from 100 bolts and 10 cartons. 20 packs need 200 bolts and 20 cartons; with 50 bolts in stock, 150 bolts are short and are *made*: 150 ÷ 100 = 1.5 runs
 *  of BOM-BOLT, so 31.5 kg of steel and 3.75 kg of zinc more.
 */

beforeEach(function () {
    Carbon::setTestNow('2026-10-12 09:30:00');
    Notification::fake();

    $this->acme = makeCompany('ACME');
    seedDefaults($this->acme);
    $this->ahd = makeLocation($this->acme, 'AHD');
    $this->mum = makeLocation($this->acme, 'MUM');

    $this->pm = makeUser(['Production Manager'], [$this->acme]);
    $this->ahdPm = makeUser(['Production Manager'], [$this->acme], [$this->ahd]);   // Ahmedabad only
    $this->approver = makeUser(['Approver'], [$this->acme]);
    $this->accounts = makeUser(['Accounts User'], [$this->acme]);
    $purchase = makeUser(['Purchase User'], [$this->acme]);
    $this->purchase = $purchase;

    $make = fn (string $name, string $unit = 'NOS', array $inv = [], array $item = []) => makeItem($this->acme, $purchase, ['item' => ['name' => $name, 'base_unit_id' => (string) unitId($this->acme, $unit), ...$item], 'uoms' => [], 'inventory' => $inv], 'approved');
    $this->bolt = $make('Hex Bolt M10');
    $this->steel = $make('Steel rod', 'KG');
    $this->zinc = $make('Zinc', 'KG');
    $this->carton = $make('Carton');
    $this->pack = $make('Bolt pack of 10');
    $this->resin = $make('Resin', 'KG', ['tracking' => 'batch', 'has_expiry' => true]);

    $this->supplier = makeLedger($this->acme, $purchase, 'supplier', ['ledger' => ['name' => 'Steel Traders', 'lead_time_days' => '7']], true, $this->accounts);

    $this->do = fn (callable $call) => inCompany($this->acme, $call);
    $this->as = function ($user) {
        $this->actingAs($user);
        app(TenantContext::class)->flush();

        return $user;
    };

    $this->stockIn = fn ($item, string $qty, string $cost, $loc = null, $batch = null, int $line = 1) => ($this->do)(fn () => app(StockService::class)->receive($item, ($loc ?? $this->ahd)->id, $qty, $cost, $batch, 'test', random_int(1, 1000000), $line));
    $this->line = fn ($item, string $qty, string $scrap = '0') => ['item_id' => (string) $item->id, 'quantity' => $qty, 'scrap_percent' => $scrap];
    $this->bill = fn (string $code, $finished, array $lines, string $out = '100') => approveDocument($this->acme, ($this->do)(function () use ($code, $finished, $lines, $out) {
        ($this->as)($this->pm);

        return app(BomService::class)->create(['code' => $code, 'item_id' => (string) $finished->id, 'output_quantity' => $out, 'remarks' => '', 'items' => $lines], $this->pm);
    }), $this->pm, $this->approver);
    $this->boltBom = fn () => ($this->bill)('BOM-BOLT', $this->bolt, [($this->line)($this->steel, '20', '5'), ($this->line)($this->zinc, '2.5')]);
    $this->packBom = fn () => ($this->bill)('BOM-PACK', $this->pack, [($this->line)($this->bolt, '100'), ($this->line)($this->carton, '10')], '10');
    $this->order = fn (Bom $bom, string $qty, $loc = null, string $start = '2026-10-12') => ($this->do)(function () use ($bom, $qty, $loc, $start) {
        ($this->as)($this->pm);

        return app(ProductionOrderService::class)->create(['location_id' => (string) ($loc ?? $this->ahd)->id, 'bom_id' => (string) $bom->id, 'planned_quantity' => $qty, 'planned_start' => $start, 'planned_end' => '2026-10-20'], $this->pm);
    });
    $this->approvedPo = function ($item, string $qty, string $rate = '50', ?string $expected = null) {
        $po = ($this->do)(fn () => app(PurchaseOrderService::class)->create(['location_id' => (string) $this->ahd->id, 'supplier_ledger_id' => (string) $this->supplier->id,
            'items' => [['item_id' => (string) $item->id, 'unit_id' => (string) $item->base_unit_id, 'quantity' => $qty, 'rate' => $rate]], ...($expected === null ? [] : ['expected_date' => $expected])], $this->purchase));

        return approveDocument($this->acme, $po, $this->purchase, $this->accounts);
    };
    $this->plan = fn ($user = null, ?array $orders = null, array $whatIf = [], ?int $branch = null, ?Carbon $today = null) => ($this->do)(function () use ($user, $orders, $whatIf, $branch, $today) {
        ($this->as)($user ?? $this->pm);

        return app(MaterialPlanner::class)->plan($orders, $whatIf, $branch, $today);
    });
    $this->rowFor = fn (array $plan, $item, $loc = null) => collect($plan['rows'])->first(fn ($r) => $r['item_id'] === $item->id && $r['location_id'] === ($loc ?? $this->ahd)->id);
});

afterEach(fn () => Carbon::setTestNow());

it('works out what an open order is short of, counting stock and what is due from suppliers', function () {
    $bom = ($this->boltBom)();
    ($this->order)($bom, '500');
    ($this->stockIn)($this->steel, '60', '50');
    ($this->stockIn)($this->zinc, '50', '80');
    ($this->approvedPo)($this->steel, '20', '50', '2026-10-20');

    $plan = ($this->plan)();
    $steel = ($this->rowFor)($plan, $this->steel);
    $zinc = ($this->rowFor)($plan, $this->zinc);

    expect($plan['rows'])->toHaveCount(2)->and($plan['short'])->toBe(1)
        ->and($steel)->toMatchArray(['required' => '105.000', 'on_hand' => '60.000', 'on_order' => '20.000', 'shortage' => '25.000', 'action' => 'buy', 'unit' => 'KG',
            'needed_by' => '2026-10-12', 'supplier_name' => 'Steel Traders', 'lead_time_days' => 7, 'order_by' => '2026-10-05', 'order_late' => true, 'arrives_late' => true,
            'unit_cost' => '50.0000', 'value' => '1250.00'])
        ->and($steel['needed_for'])->toStartWith('MO/AHD/')
        ->and($zinc)->toMatchArray(['required' => '12.500', 'on_hand' => '50.000', 'shortage' => '0.000', 'action' => 'covered'])
        ->and($plan['estimate'])->toBe('1250.00')->and($plan['estimate_missing'])->toBe(0)
        ->and($plan['orders'])->toHaveCount(1)->and($plan['orders'][0])->toMatchArray(['planned' => '500.000', 'state' => 'draft', 'short_items' => 1])
        ->and($plan['rows'][0]['item_id'])->toBe($this->steel->id);   // the short item comes first
});

it('counts only what an order still needs once material has been issued', function () {
    $bom = ($this->boltBom)();
    $order = ($this->order)($bom, '500');
    ($this->stockIn)($this->steel, '200', '50');
    ($this->stockIn)($this->zinc, '50', '80');

    ($this->do)(function () use ($order) {
        ($this->as)($this->pm);
        app(ProductionOrderService::class)->release($order, $this->pm);
        $component = $order->components()->where('item_id', $this->steel->id)->firstOrFail();
        app(ProductionOrderService::class)->issue($order->fresh(), $component->id, null, '40', 'key-steel-0001', $this->pm);
    });

    $steel = ($this->rowFor)(($this->plan)(), $this->steel);

    expect($steel)->toMatchArray(['required' => '65.000', 'on_hand' => '160.000', 'shortage' => '0.000', 'action' => 'covered']);   // 105 − 40 issued; stock fell by the 40
});

it('makes a short sub-assembly by working its own bill down to raw materials', function () {
    $bolt = ($this->boltBom)();
    $pack = ($this->packBom)();
    ($this->order)($pack, '20');
    ($this->stockIn)($this->bolt, '50', '4');
    ($this->stockIn)($this->steel, '10', '50');

    $plan = ($this->plan)();
    $bolts = ($this->rowFor)($plan, $this->bolt);
    $steel = ($this->rowFor)($plan, $this->steel);

    expect($bolts)->toMatchArray(['required' => '200.000', 'on_hand' => '50.000', 'shortage' => '150.000', 'action' => 'make'])
        ->and(($this->rowFor)($plan, $this->carton))->toMatchArray(['required' => '20.000', 'shortage' => '20.000', 'action' => 'buy'])
        ->and($steel)->toMatchArray(['required' => '31.500', 'on_hand' => '10.000', 'shortage' => '21.500', 'action' => 'buy'])
        ->and(($this->rowFor)($plan, $this->zinc))->toMatchArray(['required' => '3.750', 'shortage' => '3.750'])
        ->and($steel['needed_for'])->toBe('To make Hex Bolt M10 (31.5)')
        ->and($bolt->id)->not->toBe($pack->id);
});

it('does not make a sub-assembly that stock or production already covers', function () {
    ($this->boltBom)();
    $pack = ($this->packBom)();
    ($this->order)($pack, '20');
    ($this->stockIn)($this->bolt, '250', '4');

    $plan = ($this->plan)();

    expect(($this->rowFor)($plan, $this->bolt))->toMatchArray(['shortage' => '0.000', 'action' => 'covered'])
        ->and(($this->rowFor)($plan, $this->steel))->toBeNull();   // nothing needed to make bolts

    // an open order that will make the bolts counts as supply too
    DB::table('stock_balances')->where('item_id', $this->bolt->id)->update(['quantity' => 0, 'value' => 0]);
    ($this->order)(Bom::query()->where('code', 'BOM-BOLT')->firstOrFail(), '300');
    $again = ($this->plan)();

    expect(($this->rowFor)($again, $this->bolt))->toMatchArray(['required' => '200.000', 'in_production' => '300.000', 'shortage' => '0.000']);
});

it('cannot use an expired or quarantined batch', function () {
    $makeBatch = fn (string $no, string $expiry) => ($this->do)(function () use ($no, $expiry) {
        $b = new Batch;
        $b->forceFill(['company_id' => $this->acme->id, 'item_id' => $this->resin->id, 'batch_no' => $no, 'expiry_date' => $expiry, 'status' => 'active'])->save();

        return $b;
    });
    $batch = $makeBatch('R-1', '2026-10-20');
    $held = $makeBatch('R-2', '2027-10-20');
    ($this->stockIn)($this->resin, '40', '30', null, $batch);
    ($this->stockIn)($this->resin, '25', '30', null, $held, 2);
    DB::table('batches')->where('id', $held->id)->update(['status' => 'quarantine']);

    $bom = ($this->bill)('BOM-RESIN', $this->bolt, [($this->line)($this->resin, '50')]);
    ($this->order)($bom, '100');

    $today = ($this->rowFor)(($this->plan)(), $this->resin);
    $later = ($this->rowFor)(($this->plan)(today: Carbon::parse('2026-10-25')), $this->resin);   // the first batch has expired by then

    expect($today)->toMatchArray(['required' => '50.000', 'on_hand' => '40.000', 'held' => '25.000', 'shortage' => '10.000'])
        ->and($later)->toMatchArray(['on_hand' => '0.000', 'held' => '65.000', 'shortage' => '50.000']);
});

it('plans for one order, or for all of them together', function () {
    $bom = ($this->boltBom)();
    $first = ($this->order)($bom, '500');
    ($this->order)($bom, '100', null, '2026-10-14');

    $all = ($this->plan)();
    $one = ($this->plan)(orders: [$first->id]);
    $none = ($this->plan)(orders: []);

    expect(($this->rowFor)($all, $this->steel)['required'])->toBe('126.000')                     // 105 + 21
        ->and(($this->rowFor)($all, $this->steel)['needed_by'])->toBe('2026-10-12')               // the earliest start
        ->and(($this->rowFor)($one, $this->steel)['required'])->toBe('105.000')
        ->and($one['orders'])->toHaveCount(1)
        ->and($all['orders'])->toHaveCount(2)
        ->and($none['rows'])->toBe([])->and($none['orders'])->toBe([]);   // "these orders" with none chosen is nothing
});

it('plans a finished item nobody has ordered yet, "what if we make it"', function () {
    ($this->boltBom)();
    ($this->stockIn)($this->bolt, '100', '4');

    $what = ($this->plan)(orders: [], whatIf: [['item_id' => $this->bolt->id, 'quantity' => '300', 'location_id' => $this->ahd->id]]);

    // 300 bolts less the 100 in stock = 200 to make = two runs: 42 kg of steel and 5 kg of zinc
    expect(($this->rowFor)($what, $this->bolt))->toMatchArray(['required' => '300.000', 'on_hand' => '100.000', 'shortage' => '200.000', 'action' => 'make'])
        ->and(($this->rowFor)($what, $this->steel)['required'])->toBe('42.000')
        ->and(($this->rowFor)($what, $this->zinc)['required'])->toBe('5.000')
        ->and(($this->rowFor)($what, $this->steel)['needed_for'])->toBe('To make Hex Bolt M10 (42)')
        ->and($what['orders'])->toBe([]);

    // a branch the person does not work in, or a quantity of nothing, adds nothing
    expect(($this->plan)($this->ahdPm, [], [['item_id' => $this->bolt->id, 'quantity' => '300', 'location_id' => $this->mum->id]])['rows'])->toBe([])
        ->and(($this->plan)(null, [], [['item_id' => $this->bolt->id, 'quantity' => '0', 'location_id' => $this->ahd->id]])['rows'])->toBe([]);
});

it('leaves out finished and cancelled orders, and counts a draft', function () {
    $bom = ($this->boltBom)();
    $order = ($this->order)($bom, '500');
    $cancelled = ($this->order)($bom, '100');
    ($this->do)(function () use ($cancelled) {
        ($this->as)($this->pm);
        app(ProductionOrderService::class)->cancel($cancelled->fresh(), 'Customer changed their mind', $this->pm);
    });

    $plan = ($this->plan)();

    expect($plan['orders'])->toHaveCount(1)->and($plan['orders'][0]['id'])->toBe($order->id)
        ->and(($this->rowFor)($plan, $this->steel)['required'])->toBe('105.000');
});

it('sees only the branches the person works in, and can be narrowed to one', function () {
    $bom = ($this->boltBom)();
    ($this->order)($bom, '500');
    ($this->order)($bom, '100', $this->mum);

    $everything = ($this->plan)();
    $ahdOnly = ($this->plan)($this->ahdPm);
    $mumOnly = ($this->plan)(null, null, [], $this->mum->id);
    $refused = ($this->plan)($this->ahdPm, null, [], $this->mum->id);   // a branch the person does not work in

    expect(collect($everything['rows'])->pluck('location_id')->unique()->sort()->values()->all())->toBe([$this->ahd->id, $this->mum->id])
        ->and(collect($ahdOnly['rows'])->pluck('location_id')->unique()->all())->toBe([$this->ahd->id])
        ->and($ahdOnly['orders'])->toHaveCount(1)
        ->and(collect($mumOnly['rows'])->pluck('location_id')->unique()->all())->toBe([$this->mum->id])
        ->and($refused['rows'])->toBe([])->and($refused['orders'])->toBe([]);
});

it('says so when an item has no cost to estimate from, and never counts it as zero', function () {
    $bom = ($this->bill)('BOM-CARTON', $this->pack, [($this->line)($this->carton, '10')], '10');
    ($this->order)($bom, '10');

    $plan = ($this->plan)();

    expect(($this->rowFor)($plan, $this->carton))->toMatchArray(['shortage' => '10.000', 'unit_cost' => null, 'value' => null])
        ->and($plan['estimate'])->toBe('0.00')->and($plan['estimate_missing'])->toBe(1);
});

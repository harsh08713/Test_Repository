<?php

use App\Modules\Inventory\Services\StockService;
use App\Modules\JobWork\Http\Livewire\JobWorkItc04;
use App\Modules\JobWork\Models\JobWorkOrder;
use App\Modules\JobWork\Services\Itc04Statement;
use App\Modules\JobWork\Services\JobWorkFigures;
use App\Modules\JobWork\Services\JobWorkService;
use App\Modules\Reports\Services\ReportCatalog;
use App\Modules\Reports\Support\ReportInput;
use App\Modules\Shared\Tenancy\TenantContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

/*
 * ITC-04 working. Hand-calculated (items at 18 % GST, the Ahmedabad branch and Precision Platers both in Gujarat — 24 — so CGST 9 + SGST 9):
 *  Order: plate black bolts with zinc, 1 bolt and 0.01 kg zinc a plated bolt.
 *  10 Aug 2026, challan -1: 600 bolts (₹2,400 at ₹4) and 6 kg zinc (₹480 at ₹80).    20 Sep 2026, challan -2: 400 bolts (₹1,600) and 4 kg zinc (₹320).   → Table 4 of April–September: 4 lines, ₹4,800.
 *  5 Oct, receipt PP/77: 600 good + 20 rejected = 620 made → 620 bolts used (600 from challan -1, oldest first, and 20 from -2) and 6.2 kg zinc (6 from -1, 0.2 from -2).
 *  12 Oct, receipt PP/81: 370 good (990 made) → 370 bolts used and 5 returned unused (all from -2, which then has 5 left), 3.7 kg zinc used and 0.1 kg lost (from -2, now empty).
 *  → Table 5A of October–March: 6 lines. Used in all: 990 bolts and 9.9 kg zinc — what JobWorkFigures says. The 5 bolts left on challan -2 are due back by 20 Sep 2027.
 */

beforeEach(function () {
    Carbon::setTestNow('2026-08-01 09:00:00');
    Notification::fake();

    $this->acme = makeCompany('ACME', ['state_code' => '24']);
    seedDefaults($this->acme);
    $this->ahd = makeLocation($this->acme, 'AHD', ['state_code' => '24']);
    $this->mum = makeLocation($this->acme, 'MUM', ['state_code' => '27']);

    $this->pm = makeUser(['Production Manager'], [$this->acme]);
    $this->store = makeUser(['Inventory User'], [$this->acme]);
    $this->purchase = makeUser(['Purchase User'], [$this->acme]);
    $this->accounts = makeUser(['Accounts User'], [$this->acme]);
    $this->mumAccounts = makeUser(['Accounts User'], [$this->acme], [$this->mum]);

    $make = fn (string $name, string $unit = 'NOS') => makeItem($this->acme, $this->purchase, ['item' => ['name' => $name, 'base_unit_id' => (string) unitId($this->acme, $unit)], 'uoms' => []], 'approved');
    $this->black = $make('Hex bolt (black)');
    $this->zinc = $make('Zinc', 'KG');
    $this->plated = $make('Hex bolt (zinc plated)');
    $this->platers = makeLedger($this->acme, $this->purchase, 'supplier', ['ledger' => ['name' => 'Precision Platers']], true, $this->accounts);   // Gujarat, not registered

    $this->do = fn (callable $call) => inCompany($this->acme, $call);
    $this->as = function ($user) {
        $this->actingAs($user);
        app(TenantContext::class)->flush();

        return $user;
    };
    $this->at = fn (string $moment, callable $call) => Carbon::withTestNow($moment, fn () => ($this->do)($call));

    ($this->do)(fn () => app(StockService::class)->receive($this->black, $this->ahd->id, '1200', '4', null, 'test', 1, 1));
    ($this->do)(fn () => app(StockService::class)->receive($this->zinc, $this->ahd->id, '20', '80', null, 'test', 1, 2));

    $this->order = function (array $over = []) {
        ($this->as)($this->pm);

        return ($this->at)('2026-08-10 09:00:00', fn () => app(JobWorkService::class)->create([
            'location_id' => (string) $this->ahd->id, 'supplier_ledger_id' => (string) $this->platers->id, 'process' => 'Zinc plating', 'output_item_id' => (string) $this->plated->id,
            'expected_quantity' => '1000', 'rate' => '0.50', 'order_date' => '2026-08-10', 'expected_date' => '', 'remarks' => '',
            'lines' => [['item_id' => (string) $this->black->id, 'planned_quantity' => '1000'], ['item_id' => (string) $this->zinc->id, 'planned_quantity' => '10']], ...$over,
        ], $this->pm));
    };
    $this->lineOf = fn (JobWorkOrder $o, $item) => $o->lines()->where('item_id', $item->id)->firstOrFail()->id;
    $this->send = function (JobWorkOrder $o, string $when, string $bolts, string $zinc, string $key) {
        ($this->as)($this->store);

        return ($this->at)($when, fn () => app(JobWorkService::class)->dispatch($o->fresh(), [($this->lineOf)($o, $this->black) => ['quantity' => $bolts], ($this->lineOf)($o, $this->zinc) => ['quantity' => $zinc]], $key, $this->store));
    };
    $this->receive = function (JobWorkOrder $o, string $when, array $input, string $key) {
        ($this->as)($this->store);

        return ($this->at)($when, fn () => app(JobWorkService::class)->receive($o->fresh(), $input, $key, $this->store));
    };

    // the story of the header
    $this->story = function () {
        $order = ($this->order)();
        ($this->send)($order, '2026-08-10 11:00:00', '600', '6', 'send-0001');
        ($this->send)($order, '2026-09-20 11:00:00', '400', '4', 'send-0002');
        ($this->receive)($order, '2026-10-05 15:00:00', ['good_quantity' => '600', 'rejected_quantity' => '20', 'reject_reason' => 'Patchy plating', 'document_no' => 'PP/77'], 'recv-0001');
        ($this->receive)($order, '2026-10-12 09:30:00', ['good_quantity' => '370', 'document_no' => 'PP/81', 'returned' => [($this->lineOf)($order, $this->black) => ['quantity' => '5']],
            'wasted' => [($this->lineOf)($order, $this->zinc) => '0.1']], 'recv-0002');

        return $order->fresh();
    };
    $this->build = function (string $from, string $to, $as = null, ?int $branch = null) {
        ($this->as)($as ?? $this->accounts);

        return ($this->do)(fn () => app(Itc04Statement::class)->build($from, $to, $branch));
    };
    Carbon::setTestNow('2026-10-12 12:00:00');
});

afterEach(fn () => Carbon::setTestNow());

it('lists the challan lines sent in the period as Table 4, with the job worker’s state, UQC, value and the tax rates within one state', function () {
    $order = ($this->story)();
    $h1 = ($this->build)('2026-04-01', '2026-09-30');

    expect($h1['sent'])->toHaveCount(4)->and($h1['totals']['sent_value'])->toBe('4800.00')->and($h1['received'])->toBe([]);

    $first = $h1['sent'][0];
    expect($first['challan_no'])->toBe($order->order_number.'-1')->and($first['challan_date'])->toBe('2026-08-10')->and($first['goods_type'])->toBe('Inputs')
        ->and($first['item_name'])->toBe('Hex bolt (black)')->and($first['hsn'])->toBe('7318')->and($first['uqc'])->toBe('NOS')
        ->and($first['quantity'])->toBe('600.000')->and($first['taxable_value'])->toBe('2400.00')
        ->and($first['worker_gstin'])->toBeNull()->and($first['worker_state'])->toStartWith('24-')                       // not registered: the state stands in
        ->and([$first['cgst_rate'], $first['sgst_rate'], $first['igst_rate']])->toBe(['9', '9', null]);

    expect(collect($h1['sent'])->where('item_name', 'Zinc')->pluck('uqc')->unique()->all())->toBe(['KGS'])
        ->and(collect($h1['sent'])->pluck('challan_no')->unique()->values()->all())->toBe([$order->order_number.'-1', $order->order_number.'-2']);

    // nothing left in October–March
    expect(($this->build)('2026-10-01', '2027-03-31')['sent'])->toBe([]);
});

it('takes what came back from the oldest challan first, as Table 5A, and the material used agrees with the job work figures', function () {
    $order = ($this->story)();
    $h2 = ($this->build)('2026-10-01', '2027-03-31');
    $c1 = $order->order_number.'-1';
    $c2 = $order->order_number.'-2';

    $rows = collect($h2['received'])->map(fn (array $r) => [$r['worker_document_no'], $r['item_name'], $r['original_challan_no'], $r['used'], $r['unused'], $r['quantity'], $r['loss_quantity']])->all();
    expect($rows)->toBe([
        ['PP/77', 'Hex bolt (black)', $c1, '600.000', '0.000', '600.000', null],
        ['PP/77', 'Hex bolt (black)', $c2, '20.000', '0.000', '20.000', null],
        ['PP/77', 'Zinc', $c1, '6.000', '0.000', '6.000', null],
        ['PP/77', 'Zinc', $c2, '0.200', '0.000', '0.200', null],
        ['PP/81', 'Hex bolt (black)', $c2, '370.000', '5.000', '375.000', null],
        ['PP/81', 'Zinc', $c2, '3.700', '0.000', '3.700', '0.100'],
    ]);

    $first = $h2['received'][0];
    expect($first['nature'])->toBe('Zinc plating')->and($first['received_date'])->toBe('2026-10-05')->and($first['original_challan_date'])->toBe('2026-08-10')
        ->and($first['received_as'])->toBe('Used in 620 Hex bolt (zinc plated) received')
        ->and($h2['received'][4]['received_as'])->toBe('Used in 370 Hex bolt (zinc plated) received; returned unused')
        ->and($h2['received'][5]['loss_uqc'])->toBe('KGS');

    // the same figures as the order's own page
    $figures = ($this->do)(fn () => app(JobWorkFigures::class)->forOrder($order));
    $used = fn (string $item) => collect($h2['received'])->where('item_name', $item)->reduce(fn (string $c, array $r) => bcadd($c, $r['used'], 3), '0.000');
    expect($used('Hex bolt (black)'))->toBe(collect($figures['lines'])->firstWhere('item_name', 'Hex bolt (black)')['consumed'])
        ->and($used('Zinc'))->toBe(collect($figures['lines'])->firstWhere('item_name', 'Zinc')['consumed'])
        ->and($h2['overdue'])->toBe([]);
});

it('lists material still out past the time allowed, valued at what it cost when sent', function () {
    ($this->story)();

    // a year after challan -2 (20 Sep 2026) its 5 bolts are still out: GST treats them as supplied
    $late = ($this->build)('2027-04-01', '2027-09-30');
    expect($late['sent'])->toBe([])->and($late['received'])->toBe([])
        ->and($late['overdue'])->toHaveCount(1)
        ->and([$late['overdue'][0]['item_name'], $late['overdue'][0]['quantity'], $late['overdue'][0]['value'], $late['overdue'][0]['due_back_by']])->toBe(['Hex bolt (black)', '5.000', '20.00', '2027-09-20'])
        ->and($late['totals']['overdue_value'])->toBe('20.00');

    // not yet a year
    expect(($this->build)('2027-04-01', '2027-09-15')['overdue'])->toBe([]);
});

it('uses IGST for a job worker registered in another state, and names what the form would lack', function () {
    $mumbaiWorker = makeLedger($this->acme, $this->purchase, 'supplier', ['ledger' => ['name' => 'Mumbai Coaters', 'gstin' => gstinFor('27', 'AABCM1234C')], 'addresses' => [[
        'id' => '', 'label' => 'Works', 'is_billing' => true, 'is_shipping' => true, 'is_default_billing' => true, 'is_default_shipping' => true, 'line1' => '4 MIDC Road', 'line2' => '',
        'city' => 'Mumbai', 'state_id' => (string) stateId($this->acme, '27'), 'district_id' => '', 'pin_code' => '400093', 'gstin' => '', 'phone' => '',
    ]]], true, $this->accounts);
    $order = ($this->order)(['supplier_ledger_id' => (string) $mumbaiWorker->id]);
    ($this->send)($order, '2026-10-01 10:00:00', '100', '1', 'send-0009');

    $row = ($this->build)('2026-10-01', '2026-10-31')['sent'][0];
    expect($row['worker_gstin'])->toBe(gstinFor('27', 'AABCM1234C'))->and($row['worker_state'])->toStartWith('27-')
        ->and([$row['igst_rate'], $row['cgst_rate'], $row['sgst_rate']])->toBe(['18', null, null]);

    // a branch with no state cannot split the rates, and says so
    DB::table('locations')->where('id', $this->ahd->id)->update(['state_code' => null]);
    $s = ($this->build)('2026-10-01', '2026-10-31');
    expect($s['sent'][0]['igst_rate'])->toBeNull()->and(implode(' ', $s['problems']))->toContain('has no state');
});

it('shows only the branches a person works in, on the page and in the two reports', function () {
    ($this->story)();

    ($this->as)($this->mumAccounts);
    expect(($this->do)(fn () => app(Itc04Statement::class)->build('2026-04-01', '2027-03-31'))['sent'])->toBe([]);

    // the page: a period sets the dates; the figures follow
    ($this->as)($this->accounts);
    ($this->do)(function () {
        Livewire::test(JobWorkItc04::class)->assertOk()->assertSet('period', '2026-H2')->assertSet('from', '2026-10-01')->assertSet('to', '2027-03-31')
            ->assertSee('Table 5A')->assertSee('PP/77')
            ->set('period', '2026-H1')->assertSet('from', '2026-04-01')->assertSet('to', '2026-09-30')->assertSeeHtml('id="itc-sent-lines">4<')
            ->set('to', '2026-01-01')->assertSee('The “to” date is before the “from” date.');

        // the reports read the same statement
        $catalog = app(ReportCatalog::class);
        $sent = $catalog->find('itc04-goods-sent');
        $back = $catalog->find('itc04-goods-received');
        $user = auth()->user();
        expect($sent->collection(ReportInput::resolve($sent, ['from' => '2026-04-01', 'to' => '2026-09-30'], $user), $user))->toHaveCount(4)
            ->and($back->collection(ReportInput::resolve($back, ['from' => '2026-10-01', 'to' => '2027-03-31'], $user), $user))->toHaveCount(6)
            ->and($sent->canRun($user))->toBeTrue();
    });

    // a salesperson has no job work at all
    $bde = makeUser(['BDE / Field Salesperson'], [$this->acme]);
    ($this->as)($bde);
    ($this->do)(fn () => Livewire::test(JobWorkItc04::class)->assertForbidden());
});

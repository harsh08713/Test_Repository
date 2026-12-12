<?php

use App\Modules\Procurement\Http\Livewire\VendorScorecard;
use App\Modules\Procurement\Models\PurchaseOrder;
use App\Modules\Procurement\Models\PurchaseOrderItem;
use App\Modules\Procurement\Services\GrnService;
use App\Modules\Procurement\Services\PurchaseOrderService;
use App\Modules\Procurement\Services\VendorPerformance;
use App\Modules\Reports\Services\ReportCatalog;
use App\Modules\Reports\Support\ReportInput;
use App\Modules\Shared\Models\Scopes\Tenancy;
use App\Modules\Shared\Services\SettingsService;
use App\Modules\Shared\Tenancy\TenantContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

/*
 * Vendor performance. Hand-calculated with the default weights (delivery 40, quality 40, price 20, penalty 2 a point, grades A ≥ 85, B ≥ 70, C ≥ 50), today 12 Oct 2026:
 *  Steel Traders — 100 bolts at ₹4 (the standard cost) due 20 Oct, received 12 Oct, all accepted: on time 100 %, quality 100 %, price 100 % of standard → mark 100 → score 100, grade A.
 *  Slow Metals   — 100 bolts at ₹5 due 5 Oct, received 12 Oct (7 days late) with 80 accepted and 20 rejected; a second order due 8 Oct is still open (overdue).
 *    on time 0 ÷ (1 received + 1 overdue) = 0 %; quality 80 × 5 ÷ 100 × 5 = 80 %; price 500 ÷ 400 = 125 % → mark 100 − 25 × 2 = 50.
 *    score (0 × 40 + 80 × 40 + 50 × 20) ÷ 100 = 42.0 → grade D.
 */

beforeEach(function () {
    Carbon::setTestNow('2026-10-12 09:30:00');
    Notification::fake();

    $this->acme = makeCompany('ACME');
    seedDefaults($this->acme);
    $this->ahd = makeLocation($this->acme, 'AHD');
    $this->mum = makeLocation($this->acme, 'MUM');

    $this->purchase = makeUser(['Purchase User'], [$this->acme]);
    $this->store = makeUser(['Inventory User'], [$this->acme]);
    $this->accounts = makeUser(['Accounts User'], [$this->acme]);
    $this->bde = makeUser(['BDE / Field Salesperson'], [$this->acme]);

    $this->steel = makeLedger($this->acme, $this->purchase, 'supplier', ['ledger' => ['name' => 'Steel Traders', 'lead_time_days' => '7']], true, $this->accounts);
    $this->slow = makeLedger($this->acme, $this->purchase, 'supplier', ['ledger' => ['name' => 'Slow Metals', 'lead_time_days' => '3']], true, $this->accounts);
    $this->bolt = makeItem($this->acme, $this->purchase, ['item' => ['name' => 'MS Hex Bolt M10', 'standard_cost' => '4']], 'approved');
    $this->noCost = makeItem($this->acme, $this->purchase, ['item' => ['name' => 'Washer']], 'approved');

    $this->do = fn (callable $call) => inCompany($this->acme, $call);
    $this->line = fn ($item, string $qty, string $rate) => ['item_id' => (string) $item->id, 'unit_id' => (string) $item->base_unit_id, 'quantity' => $qty, 'rate' => $rate];
    $this->po = fn ($supplier, array $items, array $over = []) => approveDocument($this->acme, ($this->do)(fn () => app(PurchaseOrderService::class)->create(
        ['location_id' => (string) $this->ahd->id, 'supplier_ledger_id' => (string) $supplier->id, 'items' => $items, ...$over], $this->purchase,
    )), $this->purchase, $this->accounts);
    $this->lineOf = fn (PurchaseOrder $po) => PurchaseOrderItem::withoutGlobalScopes(Tenancy::SCOPES)->where('purchase_order_id', $po->id)->firstOrFail();
    $this->receive = function (PurchaseOrder $po, string $accepted, string $rejected = '0', array $over = [], bool $approve = true) {
        $line = ($this->lineOf)($po);
        $grn = ($this->do)(fn () => app(GrnService::class)->create($po->fresh(), ['lines' => [$line->id => ['accepted' => $accepted, 'rejected' => $rejected, 'reject_reason' => $rejected === '0' ? '' : 'Rusted threads']], ...$over], $this->store));

        return $approve ? approveDocument($this->acme, $grn, $this->store, $this->accounts) : $grn;
    };
    $this->perform = fn (string $from = '2026-10-01', string $to = '2026-10-31', ?int $branch = null) => ($this->do)(function () use ($from, $to, $branch) {
        $this->actingAs($this->purchase);
        app(TenantContext::class)->flush();

        return collect(app(VendorPerformance::class)->forPeriod($from, $to, $branch))->keyBy('supplier_name');
    });
    $this->scenario = function () {
        $good = ($this->po)($this->steel, [($this->line)($this->bolt, '100', '4')], ['expected_date' => '2026-10-20']);
        ($this->receive)($good, '100');
        $late = ($this->po)($this->slow, [($this->line)($this->bolt, '100', '5')], ['po_date' => '2026-10-01', 'expected_date' => '2026-10-05']);
        ($this->receive)($late, '80', '20');
        ($this->po)($this->slow, [($this->line)($this->bolt, '10', '5')], ['po_date' => '2026-10-02', 'expected_date' => '2026-10-08']);   // still owing, overdue
    };
});

afterEach(fn () => Carbon::setTestNow());

it('works the three marks, the weighted score and the grade by hand', function () {
    $w = ['delivery' => 40, 'quality' => 40, 'price' => 20, 'penalty' => 2, 'a' => 85, 'b' => 70, 'c' => 50];
    $f = ['deliveries' => 8, 'on_time' => 6, 'overdue' => 2, 'received_value' => '1000', 'accepted_value' => '950', 'ordered_value' => '1100', 'standard_value' => '1000'];

    // on time 6 ÷ (8 + 2) = 60 %, accepted 95 %, price index 110 % → mark 100 − 10 × 2 = 80; score (60·40 + 95·40 + 80·20) ÷ 100 = 78
    expect(VendorPerformance::marks($f, $w))->toBe(['on_time_percent' => '60.0', 'quality_percent' => '95.0', 'price_index' => '110.0', 'price_mark' => '80.0', 'score' => '78.0'])
        ->and(VendorPerformance::grade('78.0', $w))->toBe('B');

    // nothing to compare the price with: the other two share its weight — (60·40 + 95·40) ÷ 80 = 77.5
    expect(VendorPerformance::marks([...$f, 'standard_value' => '0'], $w))->toMatchArray(['price_index' => null, 'price_mark' => null, 'score' => '77.5'])
        // far above standard: the price mark stops at zero, never below
        ->and(VendorPerformance::marks([...$f, 'ordered_value' => '2000'], $w)['price_mark'])->toBe('0.0')
        // at or below standard: full marks
        ->and(VendorPerformance::marks([...$f, 'ordered_value' => '900'], $w)['price_mark'])->toBe('100.0')
        // nothing received, nothing owing, nothing priced: not rated, never zero
        ->and(VendorPerformance::marks(['deliveries' => 0, 'on_time' => 0, 'overdue' => 0, 'received_value' => '0', 'accepted_value' => '0', 'ordered_value' => '0', 'standard_value' => '0'], $w))
        ->toBe(['on_time_percent' => null, 'quality_percent' => null, 'price_index' => null, 'price_mark' => null, 'score' => null])
        // a weight of zero leaves that mark out of the score
        ->and(VendorPerformance::marks($f, [...$w, 'price' => 0])['score'])->toBe('77.5');

    expect(VendorPerformance::grade('85.0', $w))->toBe('A')->and(VendorPerformance::grade('84.9', $w))->toBe('B')->and(VendorPerformance::grade('70.0', $w))->toBe('B')
        ->and(VendorPerformance::grade('50.0', $w))->toBe('C')->and(VendorPerformance::grade('49.9', $w))->toBe('D')->and(VendorPerformance::grade(null, $w))->toBe('Not rated');
});

it('rates each supplier from its approved receipts and orders', function () {
    ($this->scenario)();
    $rows = ($this->perform)();

    expect($rows->keys()->all())->toBe(['Steel Traders', 'Slow Metals'])   // best score first
        ->and($rows['Steel Traders'])->toMatchArray(['deliveries' => 1, 'on_time' => 1, 'late' => 0, 'overdue_open' => 0, 'average_days_late' => null, 'on_time_percent' => '100.0', 'quality_percent' => '100.0',
            'price_index' => '100.0', 'price_mark' => '100.0', 'score' => '100.0', 'grade' => 'A', 'rejected_value' => '0.00', 'received_value' => '400.00'])
        ->and($rows['Slow Metals'])->toMatchArray(['deliveries' => 1, 'on_time' => 0, 'late' => 1, 'overdue_open' => 1, 'average_days_late' => '7.0', 'on_time_percent' => '0.0', 'quality_percent' => '80.0',
            'price_index' => '125.0', 'price_mark' => '50.0', 'score' => '42.0', 'grade' => 'D', 'received_value' => '500.00', 'rejected_value' => '100.00']);
});

it('counts only approved receipts and approved, uncancelled orders', function () {
    $good = ($this->po)($this->steel, [($this->line)($this->bolt, '100', '4')], ['expected_date' => '2026-10-20']);
    ($this->receive)($good, '100');

    // a receipt that has not been approved, and a cancelled order, change nothing
    $other = ($this->po)($this->steel, [($this->line)($this->bolt, '50', '9')], ['expected_date' => '2026-10-20']);
    ($this->receive)($other, '50', '0', [], false);
    $cancelled = ($this->po)($this->slow, [($this->line)($this->bolt, '10', '9')], ['expected_date' => '2026-10-20']);
    ($this->do)(function () use ($cancelled) {
        $this->actingAs($this->purchase);
        app(PurchaseOrderService::class)->cancel($cancelled->fresh(), 'Ordered by mistake', $this->purchase);
    });

    $rows = ($this->perform)();

    // the second order (50 at ₹9 = ₹450, with the first ₹400) is approved, so it is in the price figures; its receipt is not approved, so it is not in the deliveries
    expect($rows['Steel Traders'])->toMatchArray(['deliveries' => 1, 'ordered_value' => '850.00'])
        ->and($rows->has('Slow Metals'))->toBeFalse();
});

it('leaves a mark out when it cannot be measured, rather than scoring it zero', function () {
    $po = ($this->po)($this->steel, [($this->line)($this->noCost, '100', '2')], ['expected_date' => '2026-10-20']);   // the item has no standard cost
    ($this->receive)($po, '100');

    $row = ($this->perform)()['Steel Traders'];

    expect($row)->toMatchArray(['price_index' => null, 'price_mark' => null, 'on_time_percent' => '100.0', 'quality_percent' => '100.0', 'score' => '100.0', 'grade' => 'A']);
});

it('keeps to the period asked for and to one branch when asked', function () {
    ($this->scenario)();

    expect(($this->perform)('2026-09-01', '2026-09-30'))->toBeEmpty()
        ->and(($this->perform)('2026-10-01', '2026-10-31', $this->ahd->id)->keys()->all())->toBe(['Steel Traders', 'Slow Metals'])
        ->and(($this->perform)('2026-10-01', '2026-10-31', $this->mum->id))->toBeEmpty();
});

it('shows the scorecard to people who see purchase orders, and to nobody else', function () {
    ($this->scenario)();

    Livewire::actingAs($this->purchase)->test(VendorScorecard::class)->assertOk()->assertSee('Steel Traders')->assertSee('Slow Metals')->assertSee('42.0')->assertSee('100.0');
    Livewire::actingAs($this->purchase)->test(VendorScorecard::class)->set('from', '2026-09-01')->set('to', '2026-09-30')->assertSee('No approved receipts or orders in this period.');
    Livewire::actingAs($this->purchase)->test(VendorScorecard::class)->set('from', '2026-10-31')->set('to', '2026-10-01')->assertSee('The “from” date is after the “to” date');   // never an error page
    Livewire::actingAs($this->bde)->test(VendorScorecard::class)->assertForbidden();
});

it('is a report that exports the same rows', function () {
    ($this->scenario)();

    $report = app(ReportCatalog::class)->find('vendor-performance');
    expect($report)->not->toBeNull()->and($report->canRun($this->accounts))->toBeTrue()->and($report->canRun($this->bde))->toBeFalse();

    $rows = ($this->do)(function () use ($report) {
        $this->actingAs($this->accounts);
        app(TenantContext::class)->flush();
        $input = ReportInput::resolve($report, ['from' => '2026-10-01', 'to' => '2026-10-31'], $this->accounts);

        return iterator_to_array($report->rows($input, $this->accounts), false);
    });

    expect($rows)->toHaveCount(2)->and($rows[0]['supplier_name'])->toBe('Steel Traders')->and($rows[0]['grade'])->toBe('A')->and($rows[1]['score'])->toBe('42.0');
});

it('reads the weights and the grade cut-offs from the company settings', function () {
    ($this->scenario)();
    ($this->do)(fn () => app(SettingsService::class)->set('vendors.weight_delivery', 0, $this->acme->id));

    $rows = ($this->perform)();

    // delivery no longer counts: Slow Metals = (80 × 40 + 50 × 20) ÷ 60 = 70.0, grade B on the default cut-off
    expect($rows['Slow Metals'])->toMatchArray(['score' => '70.0', 'grade' => 'B']);
});

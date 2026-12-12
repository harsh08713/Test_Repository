<?php

use App\Modules\Analytics\Services\TodayBoard;
use App\Modules\CRM\Exceptions\FieldRuleException;
use App\Modules\Procurement\Http\Livewire\PurchaseOrderShow;
use App\Modules\Procurement\Http\Livewire\RfqForm;
use App\Modules\Procurement\Http\Livewire\RfqList;
use App\Modules\Procurement\Http\Livewire\RfqShow;
use App\Modules\Procurement\Models\PurchaseOrder;
use App\Modules\Procurement\Models\PurchaseRequisitionItem;
use App\Modules\Procurement\Models\Rfq;
use App\Modules\Procurement\Models\RfqItem;
use App\Modules\Procurement\Models\RfqQuoteLine;
use App\Modules\Procurement\Models\RfqSupplier;
use App\Modules\Procurement\Services\PurchaseOrderService;
use App\Modules\Procurement\Services\PurchaseRequisitionService;
use App\Modules\Procurement\Services\RfqComparison;
use App\Modules\Procurement\Services\RfqService;
use App\Modules\Reports\Services\ReportCatalog;
use App\Modules\Reports\Support\ReportInput;
use App\Modules\Shared\Models\Scopes\Tenancy;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

/*
 * Requests for quotation: the same lines put to several suppliers, their prices compared, a supplier chosen per line, the purchase orders made from the choice.
 * Hand-calculated: 200 bolts at ₹4.50 = ₹900.00 and at ₹4.20 = ₹840.00 (4.50 is 7.14…% above 4.20, shown 7.1); 50 nuts at ₹2 = ₹100.00; every line at its
 * lowest = ₹940.00. Today is 28-11-2026: a 12-day lead time arrives 10-12-2026, after the goods are needed (05-12-2026).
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

    $this->traders = makeLedger($this->acme, $this->purchase, 'supplier', ['ledger' => ['name' => 'Steel Traders', 'lead_time_days' => '7']], true, $this->accounts);
    $this->forge = makeLedger($this->acme, $this->purchase, 'supplier', ['ledger' => ['name' => 'Forge Works']], true, $this->accounts);
    $this->bolt = makeItem($this->acme, $this->purchase, ['item' => ['name' => 'MS Hex Bolt M10', 'standard_cost' => '4']], 'approved');
    $this->nut = makeItem($this->acme, $this->purchase, ['item' => ['name' => 'MS Hex Nut M10']], 'approved');

    $this->do = fn (callable $call) => inCompany($this->acme, $call);
    $this->service = fn () => app(RfqService::class);
    $this->row = fn ($item, string $qty, string $unit = 'NOS', array $over = []) => ['item_id' => (string) $item->id, 'unit_id' => (string) unitId($this->acme, $unit), 'quantity' => $qty, ...$over];
    $this->make = fn (array $over = [], $by = null) => ($this->do)(fn () => ($this->service)()->create([
        'location_id' => (string) $this->ahd->id, 'reply_by' => '2026-12-01', 'needed_by' => '2026-12-05',
        'items' => [($this->row)($this->bolt, '200'), ($this->row)($this->nut, '50')], 'suppliers' => [$this->traders->id, $this->forge->id], ...$over,
    ], $by ?? $this->purchase));
    $this->sent = function (array $over = []) {
        $rfq = ($this->make)($over);

        return ($this->do)(fn () => ($this->service)()->send($rfq, $this->purchase));
    };
    $this->asked = fn (Rfq $rfq, $ledger) => RfqSupplier::withoutGlobalScopes(Tenancy::SCOPES)->where('rfq_id', $rfq->id)->where('supplier_ledger_id', $ledger->id)->firstOrFail();
    $this->lineFor = fn (Rfq $rfq, $item) => RfqItem::withoutGlobalScopes(Tenancy::SCOPES)->where('rfq_id', $rfq->id)->where('item_id', $item->id)->firstOrFail();
    // $prices: list of [item, rate, lead days]
    $this->quote = fn (Rfq $rfq, $ledger, array $prices, array $over = []) => ($this->do)(fn () => ($this->service)()->recordQuote($rfq, ($this->asked)($rfq, $ledger)->id, [
        'lines' => collect($prices)->mapWithKeys(fn (array $p) => [($this->lineFor)($rfq, $p[0])->id => ['rate' => $p[1], 'lead_time_days' => $p[2] ?? '']])->all(), ...$over,
    ], $this->purchase));
    $this->quoted = function (array $over = []) {
        $rfq = ($this->sent)($over);
        ($this->quote)($rfq, $this->traders, [[$this->bolt, '4.50', '5'], [$this->nut, '2', '3']], ['quote_reference' => 'ST/Q/77', 'payment_terms' => '45 days']);
        ($this->quote)($rfq, $this->forge, [[$this->bolt, '4.20', '12']]);

        return $rfq->fresh();
    };
    $this->compare = fn (Rfq $rfq) => ($this->do)(fn () => app(RfqComparison::class)->compare($rfq->fresh(), withContext: false));
    $this->award = fn (Rfq $rfq, array $choices, array $reasons = [], $by = null) => ($this->do)(fn () => ($this->service)()->award($rfq->fresh(), $choices, $reasons, $by ?? $this->purchase));
    $this->orders = fn () => PurchaseOrder::withoutGlobalScopes(Tenancy::SCOPES)->where('company_id', $this->acme->id)->orderBy('id')->get();
});

afterEach(fn () => Carbon::setTestNow());

it('makes a numbered draft, sends it only with lines and suppliers, and then never changes its lines', function () {
    $rfq = ($this->make)(['suppliers' => []]);

    expect($rfq->rfq_number)->toBe('RFQ/AHD/26-27/00001')->and($rfq->state)->toBe('draft')
        ->and(fn () => ($this->do)(fn () => ($this->service)()->send($rfq->fresh(), $this->purchase)))->toThrow(FieldRuleException::class, 'supplier');

    ($this->do)(fn () => ($this->service)()->update($rfq->fresh(), [
        'location_id' => (string) $this->ahd->id, 'reply_by' => '2026-12-01', 'items' => [($this->row)($this->bolt, '200')], 'suppliers' => [$this->traders->id, $this->forge->id],
    ], $this->purchase));
    $sent = ($this->do)(fn () => ($this->service)()->send($rfq->fresh(), $this->purchase));

    expect($sent->state)->toBe('sent')->and($sent->sent_by)->toBe($this->purchase->id)->and($sent->items()->count())->toBe(1)->and($sent->suppliers()->count())->toBe(2)
        ->and(fn () => ($this->do)(fn () => ($this->service)()->update($sent->fresh(), ['location_id' => (string) $this->ahd->id, 'reply_by' => '2026-12-01', 'items' => [($this->row)($this->nut, '1')]], $this->purchase)))->toThrow(FieldRuleException::class)
        ->and(fn () => ($this->do)(fn () => ($this->lineFor)($sent, $this->bolt)->forceFill(['quantity' => '300'])->save()))->toThrow(LogicException::class)
        ->and(fn () => ($this->do)(fn () => ($this->lineFor)($sent, $this->bolt)->delete()))->toThrow(LogicException::class)
        ->and(fn () => ($this->do)(fn () => ($this->asked)($sent, $this->forge)->delete()))->toThrow(LogicException::class)
        ->and(fn () => ($this->do)(fn () => Rfq::query()->findOrFail($sent->id)->forceFill(['terms' => 'Changed'])->save()))->toThrow(LogicException::class)
        ->and(fn () => ($this->do)(fn () => Rfq::query()->findOrFail($sent->id)->delete()))->toThrow(LogicException::class);
});

it('refuses a request that is not sensible', function () {
    $try = fn (array $over) => fn () => ($this->make)($over);

    expect($try(['items' => []]))->toThrow(ValidationException::class)
        ->and($try(['items' => [($this->row)($this->bolt, '1'), ($this->row)($this->bolt, '2')]]))->toThrow(ValidationException::class)   // each item once
        ->and($try(['items' => [($this->row)($this->bolt, '0')]]))->toThrow(ValidationException::class)
        ->and($try(['reply_by' => '2026-11-27']))->toThrow(ValidationException::class)
        ->and($try(['needed_by' => '2026-11-01']))->toThrow(ValidationException::class)
        ->and($try(['suppliers' => ['999999']]))->toThrow(ValidationException::class)
        ->and($try(['location_id' => '999999']))->toThrow(ValidationException::class)
        ->and(Rfq::withoutGlobalScopes(Tenancy::SCOPES)->count())->toBe(0);
});

it('compares the valid quotations line by line and marks the lowest', function () {
    $rfq = ($this->quoted)();
    $c = ($this->compare)($rfq);
    $bolt = $c['lines'][($this->lineFor)($rfq, $this->bolt)->id];
    $nut = $c['lines'][($this->lineFor)($rfq, $this->nut)->id];
    $traders = ($this->asked)($rfq, $this->traders)->id;
    $forge = ($this->asked)($rfq, $this->forge)->id;

    expect($bolt['lowest_rate'])->toBe('4.2000')->and($bolt['lowest_suppliers'])->toBe([$forge])
        ->and($bolt['quotes'][$forge])->toMatchArray(['amount' => '840.00', 'lowest' => true, 'arrives' => '2026-12-10', 'late' => true])
        ->and($bolt['quotes'][$traders])->toMatchArray(['amount' => '900.00', 'lowest' => false, 'above_percent' => '7.1', 'arrives' => '2026-12-03', 'late' => false])
        ->and($nut['lowest_suppliers'])->toBe([$traders])->and($nut['quotes'])->not->toHaveKey($forge)
        ->and($c['lowest_total'])->toBe('940.00')->and($c['lines_without_quote'])->toBe(0)
        ->and($c['suppliers'][$traders])->toMatchArray(['total' => '1000.00', 'lines_quoted' => 2, 'lowest_lines' => 1, 'quote_reference' => 'ST/Q/77'])
        ->and($c['suppliers'][$forge])->toMatchArray(['total' => '840.00', 'lines_quoted' => 1, 'lowest_lines' => 1]);

    // recording a quotation again replaces its prices; once it runs out it is shown but is no longer the lowest of anything
    ($this->quote)($rfq, $this->traders, [[$this->bolt, '4.10', '5'], [$this->nut, '2', '3']], ['valid_until' => '2026-11-30']);
    expect(RfqQuoteLine::withoutGlobalScopes(Tenancy::SCOPES)->where('rfq_supplier_id', $traders)->count())->toBe(2)
        ->and(($this->compare)($rfq)['lines'][($this->lineFor)($rfq, $this->bolt)->id]['lowest_suppliers'])->toBe([$traders]);

    Carbon::setTestNow('2026-12-01 10:00:00');
    $later = ($this->compare)($rfq);
    expect($later['lines'][($this->lineFor)($rfq, $this->bolt)->id]['lowest_suppliers'])->toBe([$forge])
        ->and($later['lines'][($this->lineFor)($rfq, $this->nut)->id]['lowest_rate'])->toBeNull()
        ->and($later['lines_without_quote'])->toBe(1)->and($later['suppliers'][$traders]['expired'])->toBeTrue();
});

it('makes one draft purchase order per chosen supplier, at the quoted rates, and then is done', function () {
    $rfq = ($this->quoted)();
    $boltLine = ($this->lineFor)($rfq, $this->bolt);
    $nutLine = ($this->lineFor)($rfq, $this->nut);

    $orders = ($this->award)($rfq, [$boltLine->id => (string) ($this->asked)($rfq, $this->forge)->id, $nutLine->id => (string) ($this->asked)($rfq, $this->traders)->id]);

    expect($orders)->toHaveCount(2)->and(($this->orders)())->toHaveCount(2);

    [$traders, $forge] = [($this->orders)()->firstWhere('supplier_ledger_id', $this->traders->id), ($this->orders)()->firstWhere('supplier_ledger_id', $this->forge->id)];
    $line = fn (PurchaseOrder $o) => $o->items()->withoutGlobalScopes(Tenancy::SCOPES)->sole();

    expect($forge->approval_status->value)->toBe('draft')->and((string) $forge->total_amount)->toBe('840.00')->and($forge->expected_date->toDateString())->toBe('2026-12-10')
        ->and((string) $line($forge)->rate)->toBe('4.2000')->and((string) $line($forge)->quantity)->toBe('200.000')
        ->and((string) $traders->total_amount)->toBe('100.00')->and($traders->expected_date->toDateString())->toBe('2026-12-01')
        ->and($traders->terms)->toContain('As quoted in ST/Q/77')->toContain('Payment: 45 days')->and($traders->remarks)->toContain($rfq->rfq_number)
        ->and($rfq->fresh()->state)->toBe('awarded')->and(($this->asked)($rfq, $this->forge)->purchase_order_id)->toBe($forge->id)
        ->and((string) $boltLine->fresh()->awarded_rate)->toBe('4.2000')->and((string) $boltLine->fresh()->lowest_rate)->toBe('4.2000')->and($boltLine->fresh()->award_reason)->toBeNull()
        ->and(fn () => ($this->award)($rfq, [$boltLine->id => (string) ($this->asked)($rfq, $this->forge)->id]))->toThrow(FieldRuleException::class, 'already been ordered')
        ->and(fn () => ($this->quote)($rfq, $this->forge, [[$this->bolt, '4']]))->toThrow(FieldRuleException::class)
        ->and(fn () => ($this->do)(fn () => ($this->service)()->cancel($rfq->fresh(), 'Changed our mind', $this->purchase)))->toThrow(FieldRuleException::class)
        ->and(($this->orders)())->toHaveCount(2);
});

it('needs a reason to choose a price that is not the lowest, and shows it to whoever approves the order', function () {
    $rfq = ($this->quoted)();
    $boltLine = ($this->lineFor)($rfq, $this->bolt);
    $traders = (string) ($this->asked)($rfq, $this->traders)->id;

    try {
        ($this->award)($rfq, [$boltLine->id => $traders], [$boltLine->id => 'Cheaper']);   // too short to say anything
        $this->fail('A choice above the lowest went through without a reason.');
    } catch (ValidationException $e) {
        expect($e->errors())->toHaveKey("reasons.{$boltLine->id}")->and($e->errors()["reasons.{$boltLine->id}"][0])->toContain('4.2 from Forge Works');
    }

    expect(($this->orders)())->toHaveCount(0);

    [$order] = ($this->award)($rfq, [$boltLine->id => $traders], [$boltLine->id => 'Forge Works delivers after the line restarts; Steel Traders in 5 days']);

    expect((string) $boltLine->fresh()->awarded_rate)->toBe('4.5000')->and((string) $boltLine->fresh()->lowest_rate)->toBe('4.2000')
        ->and($boltLine->fresh()->award_reason)->toContain('after the line restarts');

    Livewire::actingAs($this->accounts)->test(PurchaseOrderShow::class, ['purchaseOrder' => ($this->do)(fn () => PurchaseOrder::query()->findOrFail($order->id))])
        ->assertSee($rfq->rfq_number)->assertSee('chosen over the lowest')->assertSee('after the line restarts');
});

it('will not choose an expired or withdrawn quotation, or nothing at all', function () {
    $rfq = ($this->quoted)();
    $boltLine = ($this->lineFor)($rfq, $this->bolt);
    $forge = ($this->asked)($rfq, $this->forge)->id;

    expect(fn () => ($this->award)($rfq, []))->toThrow(ValidationException::class, 'at least one line')
        ->and(fn () => ($this->award)($rfq, [$boltLine->id => '999999']))->toThrow(ValidationException::class);

    ($this->do)(fn () => ($this->service)()->decline($rfq->fresh(), $forge, 'Cannot hold the price after all', $this->purchase));
    expect(RfqQuoteLine::withoutGlobalScopes(Tenancy::SCOPES)->where('rfq_supplier_id', $forge)->count())->toBe(0)
        ->and(fn () => ($this->award)($rfq, [$boltLine->id => (string) $forge]))->toThrow(ValidationException::class)
        ->and(($this->compare)($rfq)['lines'][$boltLine->id]['lowest_suppliers'])->toBe([($this->asked)($rfq, $this->traders)->id]);   // the other one is now the lowest

    ($this->quote)($rfq, $this->traders, [[$this->bolt, '4.50']], ['valid_until' => '2026-11-29']);
    Carbon::setTestNow('2026-11-30 10:00:00');
    expect(fn () => ($this->award)($rfq, [$boltLine->id => (string) ($this->asked)($rfq, $this->traders)->id]))->toThrow(ValidationException::class, 'run out')
        ->and(($this->orders)())->toHaveCount(0)->and($rfq->fresh()->state)->toBe('sent');
});

it('prices a requisition and orders it through the request, never beyond what is still open', function () {
    $req = approveDocument($this->acme, ($this->do)(fn () => app(PurchaseRequisitionService::class)->create([
        'location_id' => (string) $this->ahd->id, 'needed_by' => '2026-12-10', 'purpose' => 'Line 2 assembly', 'items' => [($this->row)($this->bolt, '2', 'BOX')],
    ], $this->store)), $this->store, $this->plant);
    $reqLine = PurchaseRequisitionItem::withoutGlobalScopes(Tenancy::SCOPES)->where('purchase_requisition_id', $req->id)->sole();

    $start = ($this->do)(fn () => ($this->service)()->fromRequisition($req->id, $this->purchase));
    expect($start['location_id'])->toBe($this->ahd->id)->and($start['needed_by'])->toBe('2026-12-10')
        ->and($start['rows'])->toHaveCount(1)->and($start['rows'][0])->toMatchArray(['quantity' => '2', 'unit_id' => (string) unitId($this->acme, 'BOX'), 'requisition_item_id' => (string) $reqLine->id])
        ->and(($this->do)(fn () => ($this->service)()->fromRequisition($req->id, $this->bde)))->toBeNull()   // cannot see requisitions
        ->and(fn () => ($this->make)(['items' => [($this->row)($this->bolt, '3', 'BOX', ['requisition_item_id' => (string) $reqLine->id])]]))->toThrow(ValidationException::class, 'still open');

    $rfq = ($this->sent)(['purchase_requisition_id' => (string) $req->id, 'items' => $start['rows']]);
    ($this->quote)($rfq, $this->forge, [[$this->bolt, '420']]);   // per box

    // meanwhile someone orders 150 of the 200 bolts directly against the requisition
    ($this->do)(fn () => app(PurchaseOrderService::class)->create(['location_id' => (string) $this->ahd->id, 'supplier_ledger_id' => (string) $this->traders->id,
        'items' => [['item_id' => (string) $this->bolt->id, 'unit_id' => (string) unitId($this->acme, 'NOS'), 'quantity' => '150', 'rate' => '4.4', 'requisition_item_id' => (string) $reqLine->id]]], $this->purchase));

    $line = ($this->lineFor)($rfq, $this->bolt);
    expect(fn () => ($this->award)($rfq, [$line->id => (string) ($this->asked)($rfq, $this->forge)->id]))->toThrow(ValidationException::class, 'Forge Works: Only 50')
        ->and(($this->orders)())->toHaveCount(1)->and($rfq->fresh()->state)->toBe('sent')->and($line->fresh()->awarded_rfq_supplier_id)->toBeNull();   // nothing half done
});

it('shows the screens to the right people and works from them', function () {
    Livewire::actingAs($this->bde)->test(RfqList::class)->assertForbidden();

    Livewire::actingAs($this->purchase)->test(RfqForm::class)
        ->set('locationId', (string) $this->ahd->id)->set('replyBy', '2026-12-02')->call('pickItem', 0, $this->bolt->id)->set('rows.0.quantity', '200')
        ->call('pickSupplier', $this->traders->id)->call('pickSupplier', $this->forge->id)->call('pickSupplier', $this->forge->id)   // asked once
        ->assertCount('invited', 2)->call('save')->assertHasNoErrors();

    $rfq = Rfq::withoutGlobalScopes(Tenancy::SCOPES)->sole();
    $page = fn ($user) => Livewire::actingAs($user)->test(RfqShow::class, ['rfq' => ($this->do)(fn () => Rfq::query()->findOrFail($rfq->id))]);

    $page($this->purchase)->assertSee('Send to suppliers')->call('sendRequest')->assertHasNoErrors();
    $line = ($this->lineFor)($rfq, $this->bolt);
    $forge = ($this->asked)($rfq, $this->forge);

    $page($this->purchase)->call('startQuote', $forge->id)->set("quote.lines.{$line->id}.rate", 'abc')->call('saveQuote')->assertHasErrors("quote.lines.{$line->id}.rate")
        ->set("quote.lines.{$line->id}.rate", '4.2')->set("quote.lines.{$line->id}.lead_time_days", '6')->call('saveQuote')->assertHasNoErrors()->assertSet('quoting', 0);
    $page($this->purchase)->call('startDecline', ($this->asked)($rfq, $this->traders)->id)->set('declineReason', 'No stock until January')->call('saveDecline')->assertHasNoErrors();

    $page($this->accounts)->assertSee('Forge Works')->assertDontSee('Make purchase orders')->assertDontSee('Record quotation');
    $page($this->bde)->assertForbidden();

    expect(($this->do)(function () {
        $this->actingAs($this->purchase);

        return collect(app(TodayBoard::class)->tiles($this->purchase))->keyBy('key')['rfqs_to_decide']['count'];
    }))->toBe(1);   // everyone has answered
    Livewire::actingAs($this->purchase)->test(RfqList::class)->set('state', 'to_decide')->assertSeeHtml('wire:key="rfq-'.$rfq->id.'"');

    $page($this->purchase)->call('chooseLowest')->assertSet("choices.{$line->id}", (string) $forge->id)->call('awardAndOrder')->assertHasNoErrors();

    $order = ($this->orders)()->sole();
    expect($order->supplier_ledger_id)->toBe($this->forge->id)->and((string) $order->total_amount)->toBe('840.00')->and($order->expected_date->toDateString())->toBe('2026-12-04');

    // the request each supplier is given, as a PDF; another request's supplier row is not found
    $pdf = $this->actingAs($this->purchase)->get(route('procurement.rfqs.pdf', [$rfq->id, $forge->id]));
    $pdf->assertOk();
    expect($pdf->headers->get('content-type'))->toBe('application/pdf');
    $this->actingAs($this->purchase)->get(route('procurement.rfqs.pdf', [$rfq->id, 999999]))->assertNotFound();
    $this->actingAs($this->bde)->get(route('procurement.rfqs.pdf', [$rfq->id, $forge->id]))->assertForbidden();
});

it('lists every quoted price with what was chosen in the report', function () {
    $rfq = ($this->quoted)();
    $boltLine = ($this->lineFor)($rfq, $this->bolt);
    ($this->award)($rfq, [$boltLine->id => (string) ($this->asked)($rfq, $this->traders)->id], [$boltLine->id => 'Forge Works delivers too late for the line']);

    $report = app(ReportCatalog::class)->find('supplier-quotations');
    $rows = ($this->do)(function () use ($report) {
        $this->actingAs($this->accounts);

        return collect(iterator_to_array($report->rows(ReportInput::resolve($report, [], $this->accounts), $this->accounts), false));
    });

    expect($report->canRun($this->accounts))->toBeTrue()->and($report->canRun($this->bde))->toBeFalse()
        ->and($rows->map(fn ($r) => [$r['item_name'], $r['supplier_name'], $r['rate'], $r['amount'], $r['chosen_label'], $r['lowest_rate'], $r['award_reason']])->all())->toBe([
            ['MS Hex Bolt M10', 'Steel Traders', '4.5', '900.00', 'Yes', '4.2', 'Forge Works delivers too late for the line'],
            ['MS Hex Bolt M10', 'Forge Works', '4.2', '840.00', 'No', null, null],
            ['MS Hex Nut M10', 'Steel Traders', '2', '100.00', '', null, null],
        ])
        ->and(($this->do)(fn () => $report->summary(ReportInput::resolve($report, [], $this->accounts), $this->accounts)))->toMatchArray(['Requests' => '1', 'Lines decided' => '1', 'Chosen above the lowest' => '1']);
});

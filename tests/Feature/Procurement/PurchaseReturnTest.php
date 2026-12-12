<?php

use App\Modules\CRM\Exceptions\FieldRuleException;
use App\Modules\Inventory\Models\Batch;
use App\Modules\Inventory\Models\StockMovement;
use App\Modules\Inventory\Services\StockService;
use App\Modules\Procurement\Http\Livewire\GrnShow;
use App\Modules\Procurement\Http\Livewire\PurchaseReturnForm;
use App\Modules\Procurement\Http\Livewire\PurchaseReturnList;
use App\Modules\Procurement\Http\Livewire\PurchaseReturnShow;
use App\Modules\Procurement\Models\Grn;
use App\Modules\Procurement\Models\PurchaseOrderItem;
use App\Modules\Procurement\Models\PurchaseReturn;
use App\Modules\Procurement\Services\GrnService;
use App\Modules\Procurement\Services\PurchaseOrderService;
use App\Modules\Procurement\Services\PurchaseReturnPoster;
use App\Modules\Procurement\Services\PurchaseReturnService;
use App\Modules\Reports\Services\ReportCatalog;
use App\Modules\Reports\Support\ReportInput;
use App\Modules\Shared\Exceptions\ApprovalStateException;
use App\Modules\Shared\Models\Scopes\Tenancy;
use App\Modules\Shared\Services\ApprovalService;
use App\Modules\Shared\Tenancy\TenantContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

/*
 * Purchase returns and debit notes (PR1). Today is 12 Oct 2026. Hand-calculated: an order of 100 bolts at ₹4.50; the receipt accepts 90 and rejects 10 (₹405 into stock).
 * Returning 20 accepted and 10 rejected debits 30 × ₹4.50 = ₹135.00, of which ₹90.00 is goods out of stock.
 */

beforeEach(function () {
    Carbon::setTestNow('2026-10-12 09:30:00');
    Notification::fake();

    $this->acme = makeCompany('ACME');
    seedDefaults($this->acme);
    $this->ahd = makeLocation($this->acme, 'AHD');

    $this->purchase = makeUser(['Purchase User'], [$this->acme]);
    $this->store = makeUser(['Inventory User'], [$this->acme]);
    $this->accounts = makeUser(['Accounts User'], [$this->acme]);
    $this->bde = makeUser(['BDE / Field Salesperson'], [$this->acme]);

    $this->supplier = makeLedger($this->acme, $this->purchase, 'supplier', ['ledger' => ['name' => 'Steel Traders']], true, $this->accounts);
    $this->bolt = makeItem($this->acme, $this->purchase, ['item' => ['name' => 'MS Hex Bolt M10', 'standard_cost' => '4']], 'approved');
    $this->drug = makeItem($this->acme, $this->purchase, ['item' => ['name' => 'Paracetamol 500'], 'uoms' => [], 'inventory' => ['tracking' => 'batch', 'has_expiry' => true]], 'approved');

    $this->do = fn (callable $call) => inCompany($this->acme, $call);
    $this->receive = function ($item, string $accepted, string $rate, string $rejected = '0', array $extra = []): Grn {
        $po = approveDocument($this->acme, ($this->do)(fn () => app(PurchaseOrderService::class)->create(['location_id' => (string) $this->ahd->id, 'supplier_ledger_id' => (string) $this->supplier->id,
            'items' => [['item_id' => (string) $item->id, 'unit_id' => (string) unitId($this->acme, 'NOS'), 'quantity' => bcadd($accepted, $rejected, 3), 'rate' => $rate]]], $this->purchase)), $this->purchase, $this->accounts);
        $line = PurchaseOrderItem::withoutGlobalScopes(Tenancy::SCOPES)->where('purchase_order_id', $po->id)->firstOrFail();
        $grn = ($this->do)(fn () => app(GrnService::class)->create($po->fresh(), ['lines' => [$line->id => ['accepted' => $accepted, 'rejected' => $rejected, 'reject_reason' => $rejected === '0' ? '' : 'Rusted threads', ...$extra]]], $this->store));

        return approveDocument($this->acme, $grn, $this->store, $this->accounts);
    };
    $this->lineOf = fn (Grn $grn) => ($this->do)(fn () => $grn->items()->firstOrFail());
    $this->make = fn (Grn $grn, array $accepted = [], array $rejected = [], array $over = []) => ($this->do)(fn () => app(PurchaseReturnService::class)->create($grn->fresh(), [
        'reason' => 'Damaged in transit', 'lines' => ['accepted' => $accepted, 'rejected' => $rejected], ...$over,
    ], $this->store));
    $this->submit = fn (PurchaseReturn $r) => ($this->do)(fn () => app(ApprovalService::class)->submit($r->fresh(), $this->store));
    $this->approve = fn (PurchaseReturn $r) => approveDocument($this->acme, $r, $this->store, $this->accounts);
    $this->onHand = fn ($item) => (string) DB::table('stock_balances')->where('item_id', $item->id)->where('location_id', $this->ahd->id)->sum('quantity');
});

afterEach(fn () => Carbon::setTestNow());

it('sends back accepted goods from stock and rejected goods for the debit note, valued at the receipt’s own cost', function () {
    $grn = ($this->receive)($this->bolt, '90', '4.5', '10');
    $line = ($this->lineOf)($grn);
    $return = ($this->make)($grn, [$line->id => '20'], [$line->id => '10']);

    expect($return->return_number)->toBe('PR/AHD/26-27/00001')
        ->and((string) $return->total_value)->toBe('135.00')
        ->and((string) $return->stock_value)->toBe('90.00')
        ->and($return->supplier_name)->toBe('Steel Traders')
        ->and(($this->do)(fn () => $return->items()->pluck('kind')->all()))->toBe(['accepted', 'rejected'])
        ->and(($this->onHand)($this->bolt))->toBe('90.000');   // nothing leaves until it is approved
});

it('takes the accepted goods out of stock once when approved, at the pool’s average, while the supplier is debited at the receipt’s cost', function () {
    $grn = ($this->receive)($this->bolt, '90', '4.5');      // 90 at ₹4.50 = ₹405
    ($this->receive)($this->bolt, '100', '5.5');            // + 100 at ₹5.50 = ₹550: 190 for ₹955
    $return = ($this->make)($grn, [($this->lineOf)($grn)->id => '20']);

    $approved = ($this->approve)($return);
    expect($approved->isPosted())->toBeTrue()->and($approved->post_error)->toBeNull()
        ->and((string) $approved->total_value)->toBe('90.00')
        ->and(($this->onHand)($this->bolt))->toBe('170.000');

    // out at the average: 955 × 20 ÷ 190 = 100.526… → ₹100.53
    $out = StockMovement::withoutGlobalScopes(Tenancy::SCOPES)->where('movement_type', StockMovement::PURCHASE_RETURN)->sole();
    expect((string) $out->quantity)->toBe('-20.000')->and((string) $out->value)->toBe('-100.53')
        ->and($out->source_type)->toBe('purchase_return')->and($out->source_id)->toBe($approved->id);

    // asking again, from anywhere, changes nothing
    expect(app(PurchaseReturnPoster::class)->post($approved))->toBeFalse();
    $this->artisan('procurement:post-returns')->assertSuccessful();
    expect(StockMovement::withoutGlobalScopes(Tenancy::SCOPES)->where('movement_type', StockMovement::PURCHASE_RETURN)->count())->toBe(1);
});

it('never sends back more than was accepted or rejected, counting returns that wait or are approved but not drafts, and checks again when one is sent', function () {
    $grn = ($this->receive)($this->bolt, '90', '4.5', '10');
    $line = ($this->lineOf)($grn);

    $first = ($this->make)($grn, [$line->id => '60']);
    $second = ($this->make)($grn, [$line->id => '60']);   // two drafts of 60 fit: a draft reserves nothing

    ($this->submit)($first);
    expect(fn () => ($this->submit)($second))->toThrow(ApprovalStateException::class, 'more than the receipt still allows')
        ->and(fn () => ($this->make)($grn, [$line->id => '31']))->toThrow(ValidationException::class)    // 90 − 60 = 30 left
        ->and(fn () => ($this->make)($grn, [], [$line->id => '11']))->toThrow(ValidationException::class) // only 10 were rejected
        ->and(fn () => ($this->make)($grn, [$line->id => '0']))->toThrow(ValidationException::class);    // nothing to send back
});

it('refuses goods that are no longer on hand, and records a posting that fails and puts it right when stock is back', function () {
    $grn = ($this->receive)($this->bolt, '90', '4.5');
    $line = ($this->lineOf)($grn);
    ($this->do)(fn () => app(StockService::class)->issue($this->bolt->fresh(), $this->ahd->id, '85', null, 'test', 1, 1));

    expect(fn () => ($this->make)($grn, [$line->id => '10']))->toThrow(ValidationException::class);   // only 5 on hand

    $return = ($this->make)($grn, [$line->id => '5']);
    ($this->submit)($return);
    ($this->do)(fn () => app(StockService::class)->issue($this->bolt->fresh(), $this->ahd->id, '5', null, 'test', 2, 1));   // used meanwhile
    ($this->do)(fn () => app(ApprovalService::class)->approve($return->fresh(), $this->accounts));

    $failed = ($this->do)(fn () => $return->fresh());
    expect($failed->isApproved())->toBeTrue()->and($failed->posted_at)->toBeNull()->and($failed->post_error)->toContain('on hand');

    ($this->receive)($this->bolt, '10', '4.5');
    $this->artisan('procurement:post-returns')->assertSuccessful();
    expect(($this->do)(fn () => $return->fresh())->isPosted())->toBeTrue()->and(($this->onHand)($this->bolt))->toBe('5.000');
});

it('sends a batch back from the batch the receipt brought in, even one on quality hold', function () {
    $grn = ($this->receive)($this->drug, '100', '1.2', '0', ['batch_no' => 'P-1', 'expiry_date' => '2027-08-31']);
    $batch = Batch::withoutGlobalScopes(Tenancy::SCOPES)->where('batch_no', 'P-1')->sole();
    DB::table('batches')->where('id', $batch->id)->update(['status' => 'quarantine']);   // failed its inspection: going back is what the hold is for

    $approved = ($this->approve)(($this->make)($grn, [($this->lineOf)($grn)->id => '40']));

    expect($approved->isPosted())->toBeTrue()
        ->and(($this->do)(fn () => $approved->items()->value('batch_id')))->toBe($batch->id)
        ->and((string) DB::table('stock_balances')->where('batch_id', $batch->id)->value('quantity'))->toBe('60.000');
});

it('returns only against an approved receipt that is in stock, between its date and today, and asks why', function () {
    $po = approveDocument($this->acme, ($this->do)(fn () => app(PurchaseOrderService::class)->create(['location_id' => (string) $this->ahd->id, 'supplier_ledger_id' => (string) $this->supplier->id,
        'items' => [['item_id' => (string) $this->bolt->id, 'unit_id' => (string) unitId($this->acme, 'NOS'), 'quantity' => '10', 'rate' => '4']]], $this->purchase)), $this->purchase, $this->accounts);
    $draft = ($this->do)(fn () => app(GrnService::class)->create($po->fresh(), ['lines' => [PurchaseOrderItem::withoutGlobalScopes(Tenancy::SCOPES)->where('purchase_order_id', $po->id)->value('id') => ['accepted' => '10']]], $this->store));

    expect(fn () => ($this->make)($draft, [($this->lineOf)($draft)->id => '1']))->toThrow(FieldRuleException::class);

    $grn = ($this->receive)($this->bolt, '20', '4');
    $line = ($this->lineOf)($grn);
    $errors = function (array $over) use ($grn, $line) {
        try {
            ($this->make)($grn, [$line->id => '1'], [], $over);
        } catch (ValidationException $e) {
            return array_keys($e->errors());
        }

        return [];
    };

    expect($errors(['return_date' => '2026-10-01']))->toBe(['return_date'])
        ->and($errors(['return_date' => '2026-10-13']))->toBe(['return_date'])
        ->and($errors(['reason' => '']))->toBe(['reason'])
        ->and($errors(['vehicle_no' => 'GJ-01 AB-1234']))->toBe([]);
});

it('offers a return on the receipt, previews and saves it on the form, shows it with its debit note, and keeps it from who may not see it', function () {
    $grn = ($this->receive)($this->bolt, '90', '4.5', '10');
    $line = ($this->lineOf)($grn);

    Livewire::actingAs($this->store)->test(GrnShow::class, ['grn' => $grn])->assertSeeHtml(route('procurement.returns.create', $grn));

    Livewire::actingAs($this->store)->test(PurchaseReturnForm::class, ['grn' => $grn->id])
        ->set('quantities.accepted.'.$line->id, '10')
        ->set('quantities.rejected.'.$line->id, '2')
        ->assertSee('54.00')                     // 12 × ₹4.50
        ->set('reason', 'Wrong grade supplied')
        ->call('save')
        ->assertHasNoErrors()
        ->assertRedirect();

    $return = ($this->do)(fn () => PurchaseReturn::query()->sole());
    Livewire::actingAs($this->store)->test(PurchaseReturnShow::class, ['purchaseReturn' => $return])->assertSee('Wrong grade supplied')->assertSee('54.00');
    Livewire::actingAs($this->accounts)->test(PurchaseReturnList::class)->assertSeeHtml('wire:key="prn-'.$return->id.'"');

    $pdf = $this->actingAs($this->store)->get(route('procurement.returns.pdf', $return));
    $pdf->assertOk();
    expect($pdf->headers->get('content-type'))->toBe('application/pdf');

    Livewire::actingAs($this->bde)->test(PurchaseReturnList::class)->assertForbidden();
    $this->actingAs($this->bde)->get(route('procurement.returns.pdf', $return))->assertForbidden();

    // the register lists both lines
    $this->actingAs($this->accounts);
    app(TenantContext::class)->flush();
    $rows = ($this->do)(function () {
        $report = app(ReportCatalog::class)->find('purchase-returns');

        return iterator_to_array($report->rows(ReportInput::resolve($report, ['from' => '2026-10-01', 'to' => '2026-10-31'], $this->accounts), $this->accounts));
    });
    expect(array_column($rows, 'kind_label'))->toBe(['From stock', 'Rejected at receipt'])->and(array_column($rows, 'amount'))->toBe(['45.00', '9.00']);
});

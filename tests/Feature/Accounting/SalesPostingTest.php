<?php

use App\Models\User;
use App\Modules\Accounting\Enums\VoucherType;
use App\Modules\Accounting\Http\Livewire\AutomaticPosting;
use App\Modules\Accounting\Http\Livewire\VoucherShow;
use App\Modules\Accounting\Models\Bill;
use App\Modules\Accounting\Models\BillAllocation;
use App\Modules\Accounting\Models\PostingRule;
use App\Modules\Accounting\Models\Voucher;
use App\Modules\Accounting\Services\BookLocks;
use App\Modules\Accounting\Services\FinancialYears;
use App\Modules\Accounting\Services\LedgerFreezes;
use App\Modules\Accounting\Services\Outstanding;
use App\Modules\Accounting\Services\PostingRules;
use App\Modules\Accounting\Services\SalesPosting;
use App\Modules\Accounting\Services\VoucherService;
use App\Modules\CRM\Exceptions\FieldRuleException;
use App\Modules\Masters\Models\Ledger;
use App\Modules\Sales\Http\Livewire\Invoices\SalesInvoiceShow;
use App\Modules\Sales\Models\SalesInvoice;
use App\Modules\Sales\Models\SalesInvoiceItem;
use App\Modules\Sales\Services\SalesOrderService;
use App\Modules\Sales\Services\SalesReturnService;
use App\Modules\Shared\Enums\DocumentType;
use App\Modules\Shared\Models\Scopes\Tenancy;
use App\Modules\Shared\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

/*
 * A3a — sales to the books automatically. Once a company switches automatic posting on (from a day on or after the books begin), an issued invoice is a sales
 * voucher (customer Dr; sales, output GST, round-off Cr), an approved return a credit note voucher (the other way, the customer's line marked `source`), a
 * cancelled invoice's voucher is reversed — each once, under the document's own number, approved already and posted by VoucherPoster. A document that cannot
 * be posted yet (no account for a line, a book lock, a frozen account) waits and says why; the sweep posts it once the way is clear.
 *
 * Each invoice here: 10 bolts at ₹125.50 (18 %) and 2.5 kg of wire at ₹80 (12 %) within Gujarat — taxable ₹1,455.00, CGST + SGST, ₹1,705.00 after rounding.
 */

beforeEach(function () {
    Carbon::setTestNow('2026-10-12 09:30:00');
    Notification::fake();
    Mail::fake();

    $this->acme = makeCompany('ACME', ['state_code' => '24', 'gstin' => gstinFor('24', 'ABCDE1234F'), 'pan' => 'ABCDE1234F']);
    seedDefaults($this->acme);
    $this->ahd = makeLocation($this->acme, 'AHD', ['state_code' => '24']);

    $this->accounts = makeUser(['Accounts User'], [$this->acme]);
    $this->finance = makeUser(['Finance Controller'], [$this->acme]);
    $this->manager = makeUser(['Sales Manager'], [$this->acme]);
    $this->bde = makeUser(['BDE / Field Salesperson'], [$this->acme], [$this->ahd]);
    $this->approver = makeUser(['Approver'], [$this->acme]);
    makeTeam($this->acme, $this->manager, [$this->bde]);

    $this->customer = makeCustomer($this->acme, 'Shree Ganesh Industries', ['credit_days' => '30']);
    $this->bolt = makeUsableItem($this->acme);
    $this->wire = makeUsableItem($this->acme, 'Steel Wire 2mm', ['base_unit_id' => (string) unitId($this->acme, 'KG'), 'gst_rate' => '12']);
    makeStandardRate($this->acme, $this->bolt, $this->ahd, '125.50');
    makeStandardRate($this->acme, $this->wire, $this->ahd, '80');

    $general = fn (string $name, string $group) => makeLedger($this->acme, $this->accounts, 'general', ['ledger' => ['name' => $name, 'account_group_id' => (string) groupId($this->acme, $group)]], true);
    $this->sales = $general('Sales', '3300');
    $this->salesTraded = $general('Sales – traded goods', '3300');
    $this->salesWire = $general('Sales – wire', '3300');
    $this->salesReturns = $general('Sales Returns', '3300');
    $this->cgst = $general('Output CGST', '2210');
    $this->sgst = $general('Output SGST', '2210');
    $this->igst = $general('Output IGST', '2210');
    $this->roundOff = $general('Round Off', '3200');
    $this->capital = $general('Share Capital', '2100');

    $this->start = app(FinancialYears::class)->firstChoices($this->acme->id)[0]['starts_on'];   // 2026-04-01
    inCompany($this->acme, fn () => app(FinancialYears::class)->open($this->acme->id, $this->accounts, $this->start));

    $this->do = function (callable $step, ?User $as = null) {
        return inCompany($this->acme, function () use ($step, $as) {
            $as && Auth::setUser($as);
            app(TenantContext::class)->flush();

            return $step();
        });
    };
    $this->rules = fn () => app(PostingRules::class);
    $this->rule = fn (string $rule, Ledger $ledger, ?int $item = null, ?int $group = null) => ($this->do)(fn () => ($this->rules)()->save($rule, $item, $group, $ledger->id, $this->finance), $this->finance);
    // the company's accounts (all but sales returns, which fall back to sales), and the start
    $this->setUp = function (bool $withSgst = true) {
        foreach (['sales' => $this->sales, 'output_cgst' => $this->cgst, 'output_igst' => $this->igst, 'round_off' => $this->roundOff] + ($withSgst ? ['output_sgst' => $this->sgst] : []) as $rule => $ledger) {
            ($this->rule)($rule, $ledger);
        }
    };
    $this->switchOn = fn (?string $from = null) => ($this->do)(fn () => ($this->rules)()->setStart($from ?? '2026-10-01', $this->finance), $this->finance);

    // an approved order of the BDE's — its invoice is made on approval (and posted, when posting is on)
    $this->invoice = function (): SalesInvoice {
        $deal = approveDocument($this->acme, makeDeal($this->acme, $this->bde, makeLead($this->acme, $this->bde, $this->ahd, [], [lineRow($this->bolt, '10', ''), lineRow($this->wire, '2.5', '')]),
            ['customer_ledger_id' => (string) $this->customer->id]), $this->bde, $this->approver);

        return makeSalesOrder($this->acme, $this->bde, $deal, $this->customer, [], null, 'approved', $this->approver)->invoice;
    };
    $this->voucherOf = fn (SalesInvoice $i, string $event = 'post') => app(SalesPosting::class)->madeFor(SalesPosting::INVOICE, $i->id, $event);
    // ledger id → [debit, credit] of a voucher's lines
    $this->linesOf = fn (Voucher $v) => $v->lines()->orderBy('line_no')->get()->mapWithKeys(fn ($l) => [$l->ledger_id => [(string) $l->debit, (string) $l->credit]])->all();
    $this->entries = fn (?int $voucherId = null) => DB::table('ledger_entries')->where('company_id', $this->acme->id)->when($voucherId, fn ($q) => $q->where('voucher_id', $voucherId));
    $this->cancel = fn (SalesInvoice $i) => ($this->do)(fn () => app(SalesOrderService::class)->cancel($i->order->fresh(), 'Customer withdrew', $this->manager), $this->manager);
    $this->waiting = fn () => app(SalesPosting::class)->waiting($this->acme->id, null);
});

afterEach(fn () => Carbon::setTestNow());

// ---- an invoice ------------------------------------------------------------------------------------------------------------------------

it('puts an issued invoice in the books as a sales voucher under its own number — once — and leaves its bill as the only bill', function () {
    ($this->setUp)();
    ($this->switchOn)();

    $invoice = ($this->invoice)()->fresh();
    $voucher = ($this->voucherOf)($invoice);

    expect($voucher)->not->toBeNull()
        ->and($voucher->voucher_type)->toBe(VoucherType::Sales)->and($voucher->isAutomatic())->toBeTrue()->and($voucher->isPosted())->toBeTrue()
        ->and($voucher->voucher_number)->toBe($invoice->invoice_number)->and($voucher->voucher_date->toDateString())->toBe('2026-10-12')
        ->and($voucher->location_id)->toBe($this->ahd->id)->and($voucher->approved_by)->toBe($this->approver->id)
        ->and((string) $voucher->total_amount)->toBe('1705.00')
        ->and(($this->linesOf)($voucher))->toBe([
            $this->customer->id => ['1705.00', '0.00'],
            $this->sales->id => ['0.00', '1455.00'],
            $this->cgst->id => ['0.00', (string) $invoice->cgst_total],
            $this->sgst->id => ['0.00', (string) $invoice->sgst_total],
            $this->roundOff->id => ['0.00', (string) $invoice->round_off],
        ])
        ->and(bcadd(bcadd('1455.00', bcadd((string) $invoice->cgst_total, (string) $invoice->sgst_total, 2), 2), (string) $invoice->round_off, 2))->toBe('1705.00')
        ->and(($this->entries)($voucher->id)->count())->toBe(5);

    // asked again — the hook replayed, the sweep, the command: still one voucher, still five entries
    app(SalesPosting::class)->postInvoice($invoice->id);
    Artisan::call('accounts:auto-post');
    expect(Voucher::withoutGlobalScopes(Tenancy::SCOPES)->where('source_type', SalesPosting::INVOICE)->where('source_id', $invoice->id)->count())->toBe(1)
        ->and(($this->entries)()->count())->toBe(5);

    // the customer owes the invoice once: its own bill, nothing on account, no second bill from the voucher
    $position = app(Outstanding::class)->position($this->acme->id, $this->customer->id, Bill::RECEIVABLE);
    expect(Bill::withoutGlobalScopes(Tenancy::SCOPES)->where('ledger_id', $this->customer->id)->count())->toBe(1)
        ->and($position)->toMatchArray(['outstanding' => '1705.00', 'on_account' => '0.00', 'net' => '1705.00'])
        ->and(app(SalesPosting::class)->waiting($this->acme->id, null))->toHaveCount(0);
});

it('credits each line to the most specific account — the item, its group, the nearest parent group, then the company', function () {
    ($this->setUp)();
    $parent = itemGroupId($this->acme, 'MET', 'Metals');
    $child = itemGroupId($this->acme, 'FAS', 'Fasteners');
    DB::table('item_groups')->where('id', $child)->update(['parent_id' => $parent]);
    DB::table('items')->where('id', $this->bolt->id)->update(['item_group_id' => $child]);
    DB::table('items')->where('id', $this->wire->id)->update(['item_group_id' => $parent]);

    $resolve = fn () => ($this->rules)()->resolver($this->acme->id);
    expect($resolve()('sales', $this->bolt->id))->toBe($this->sales->id);              // the company's

    ($this->rule)('sales', $this->salesTraded, null, $parent);
    expect($resolve()('sales', $this->bolt->id))->toBe($this->salesTraded->id)          // up the tree to the parent
        ->and($resolve()('sales', $this->wire->id))->toBe($this->salesTraded->id);

    ($this->rule)('sales', $this->sales, null, $child);
    ($this->rule)('sales', $this->salesWire, $this->wire->id);
    expect($resolve()('sales', $this->bolt->id))->toBe($this->sales->id)               // the nearer group
        ->and($resolve()('sales', $this->wire->id))->toBe($this->salesWire->id)        // the item's own
        ->and($resolve()('sales', null))->toBe($this->sales->id)
        ->and($resolve()('output_cgst', $this->bolt->id))->toBe($this->cgst->id);

    // saving the same scope again changes the rule, it does not add one
    ($this->rule)('sales', $this->salesTraded, $this->wire->id);
    expect(PostingRule::withoutGlobalScopes(Tenancy::SCOPES)->where('company_id', $this->acme->id)->where('item_id', $this->wire->id)->count())->toBe(1);
    ($this->rule)('sales', $this->salesWire, $this->wire->id);

    ($this->switchOn)();
    $voucher = ($this->voucherOf)(($this->invoice)());
    expect(($this->linesOf)($voucher))->toMatchArray([$this->sales->id => ['0.00', '1255.00'], $this->salesWire->id => ['0.00', '200.00']]);
});

it('posts nothing before the start day or with posting off, and the sweep posts those dated from the day it is switched on', function () {
    ($this->setUp)();
    $invoice = ($this->invoice)();
    expect(($this->voucherOf)($invoice))->toBeNull()->and(($this->waiting)())->toHaveCount(0);

    ($this->switchOn)('2026-10-13');   // the day after: this invoice is never posted
    expect(app(SalesPosting::class)->postInvoice($invoice->id))->toBeNull()->and(($this->waiting)())->toHaveCount(0);
    Artisan::call('accounts:auto-post');
    expect(($this->voucherOf)($invoice))->toBeNull();

    ($this->switchOn)('2026-10-12');
    expect(($this->waiting)())->toHaveCount(1)->and(($this->waiting)()[0]->reason)->toContain('Ready');
    Artisan::call('accounts:auto-post');
    expect(($this->voucherOf)($invoice)?->isPosted())->toBeTrue();

    // the start: a real day, not before the books begin, set only by someone who may set the rules
    expect(fn () => ($this->do)(fn () => ($this->rules)()->setStart('2026-03-31', $this->finance), $this->finance))->toThrow(ValidationException::class)
        ->and(fn () => ($this->do)(fn () => ($this->rules)()->setStart('2026-02-30', $this->finance), $this->finance))->toThrow(ValidationException::class)
        ->and(fn () => ($this->do)(fn () => ($this->rules)()->setStart('2026-10-01', $this->accounts), $this->accounts))->toThrow(AuthorizationException::class);

    ($this->do)(fn () => ($this->rules)()->setStart(null, $this->finance), $this->finance);
    $next = ($this->invoice)();
    expect(($this->voucherOf)($next))->toBeNull()->and(($this->rules)()->start($this->acme->id))->toBeNull();
});

it('waits, saying why, while an account is missing, the books are locked or an account is frozen — and posts once the way is clear', function () {
    ($this->setUp)(withSgst: false);
    ($this->switchOn)();

    $invoice = ($this->invoice)();
    expect(($this->voucherOf)($invoice))->toBeNull()->and(($this->waiting)()[0]->reason)->toContain('Output SGST');

    // a frozen account
    ($this->rule)('output_sgst', $this->sgst);
    ($this->do)(fn () => app(LedgerFreezes::class)->set($this->sgst, true, 'Under audit', $this->finance), $this->finance);
    Artisan::call('accounts:auto-post');
    expect(($this->voucherOf)($invoice))->toBeNull()->and(($this->waiting)()[0]->reason)->toContain('frozen');

    ($this->do)(fn () => app(LedgerFreezes::class)->set($this->sgst->fresh(), false, 'Audit done', $this->finance), $this->finance);
    Artisan::call('accounts:auto-post');
    expect(($this->voucherOf)($invoice)?->isPosted())->toBeTrue();

    // an invoice made while posting was off, then the books locked through its day (a lock covers only days gone by): it waits
    ($this->do)(fn () => ($this->rules)()->setStart(null, $this->finance), $this->finance);
    $locked = ($this->invoice)();
    Carbon::setTestNow('2026-10-13 10:00:00');
    ($this->do)(fn () => app(BookLocks::class)->set($this->acme->id, null, '2026-10-12', 'Month closed', $this->finance), $this->finance);
    ($this->switchOn)();
    Artisan::call('accounts:auto-post');
    expect(($this->voucherOf)($locked))->toBeNull()->and(collect(($this->waiting)())->firstWhere('id', $locked->id)->reason)->toContain('locked');
});

it('posts an invoice to another state to output IGST, and a round-off down as a debit', function () {
    ($this->setUp)();
    $invoice = ($this->invoice)();   // made before posting is on: nothing posted yet

    // the same invoice as if to Maharashtra, rounded down (the documents themselves are fixed; this changes the stored row only for the test)
    $tax = bcadd((string) $invoice->cgst_total, (string) $invoice->sgst_total, 2);
    $grand = bcadd(bcadd('1455.00', $tax, 2), '-0.40', 2);
    DB::table('sales_invoices')->where('id', $invoice->id)->update(['cgst_total' => 0, 'sgst_total' => 0, 'igst_total' => $tax, 'round_off' => '-0.40', 'grand_total' => $grand]);

    ($this->switchOn)();
    $voucher = app(SalesPosting::class)->postInvoice($invoice->id);

    expect($voucher?->isPosted())->toBeTrue()->and(($this->linesOf)($voucher))->toBe([
        $this->customer->id => [$grand, '0.00'],
        $this->sales->id => ['0.00', '1455.00'],
        $this->igst->id => ['0.00', $tax],
        $this->roundOff->id => ['0.40', '0.00'],
    ]);
});

// ---- cancelling ------------------------------------------------------------------------------------------------------------------------

it('reverses a posted sales voucher when its invoice is cancelled — once — and the books net to nothing', function () {
    ($this->setUp)();
    ($this->switchOn)();
    $invoice = ($this->invoice)();
    $original = ($this->voucherOf)($invoice);

    Carbon::setTestNow('2026-10-15 11:00:00');
    ($this->cancel)($invoice);

    $reversal = ($this->voucherOf)($invoice, 'cancel');
    expect($reversal)->not->toBeNull()->and($reversal->isPosted())->toBeTrue()->and($reversal->isAutomatic())->toBeTrue()
        ->and($reversal->voucher_number)->toBe($invoice->invoice_number.'-REV')->and($reversal->voucher_date->toDateString())->toBe('2026-10-15')
        ->and($reversal->reverses_voucher_id)->toBe($original->id)->and($original->fresh()->reversed_at)->not->toBeNull()
        ->and(($this->linesOf)($reversal)[$this->customer->id])->toBe(['0.00', '1705.00']);

    $net = ($this->entries)()->groupBy('ledger_id')->selectRaw('ledger_id, SUM(debit) - SUM(credit) AS net')->pluck('net', 'ledger_id')->map(fn ($n) => (string) $n)->unique()->values()->all();
    expect($net)->toBe(['0.00']);

    app(SalesPosting::class)->cancelInvoice($invoice->id);
    Artisan::call('accounts:auto-post');
    expect(Voucher::withoutGlobalScopes(Tenancy::SCOPES)->where('source_id', $invoice->id)->where('source_type', SalesPosting::INVOICE)->count())->toBe(2);

    // nobody reverses an automatic voucher by hand (it follows its invoice)
    expect(fn () => ($this->do)(fn () => app(VoucherService::class)->reverse($original->fresh(), '2026-10-15', 'Trying by hand', $this->finance), $this->finance))
        ->toThrow(FieldRuleException::class);
});

it('withdraws a sales voucher that never reached the books when its invoice is cancelled, and lists one made but not posted', function () {
    ($this->setUp)();
    $invoice = ($this->invoice)();
    ($this->switchOn)();

    // a voucher made but not yet posted (as when the poster failed): made from the plan, not posted
    $plan = app(SalesPosting::class)->plan(SalesPosting::INVOICE, $invoice->id);
    $made = app(VoucherService::class)->createAutomatic($plan['header'], $plan['lines'], $plan['approved_by'], $plan['made_by']);
    expect($made->isPosted())->toBeFalse()->and(collect(($this->waiting)())->pluck('kind')->all())->toBe(['unposted']);

    ($this->cancel)($invoice);

    expect($made->fresh()->isCancelled())->toBeTrue()->and($made->fresh()->cancel_reason)->toContain('cancelled before it reached the books')
        ->and(($this->voucherOf)($invoice, 'cancel'))->toBeNull()->and(($this->entries)()->count())->toBe(0)->and(($this->waiting)())->toHaveCount(0);

    // nothing else may change on an automatic voucher
    expect(fn () => $made->fresh()->forceFill(['narration' => 'changed'])->save())->toThrow(LogicException::class);
});

// ---- returns ----------------------------------------------------------------------------------------------------------------------------

it('puts an approved return in the books as a credit note voucher, with no second credit to the customer in what they owe', function () {
    ($this->setUp)();
    ($this->switchOn)();
    $invoice = ($this->invoice)();
    $boltLine = SalesInvoiceItem::query()->where('sales_invoice_id', $invoice->id)->where('item_name', 'MS Hex Bolt M10')->firstOrFail();

    $return = ($this->do)(fn () => app(SalesReturnService::class)->create($invoice->fresh(), ['return_type' => 'return', 'reason' => 'Damaged in transit', 'lines' => [$boltLine->id => '4']], $this->accounts), $this->accounts);
    expect(app(SalesPosting::class)->madeFor(SalesPosting::RETURN, $return->id, 'post'))->toBeNull();   // a draft posts nothing

    approveDocument($this->acme, $return, $this->accounts, $this->approver);
    $return = $return->fresh();
    $note = app(SalesPosting::class)->madeFor(SalesPosting::RETURN, $return->id, 'post');
    $tax = bcadd((string) $return->cgst_total, (string) $return->sgst_total, 2);

    expect($note)->not->toBeNull()->and($note->voucher_type)->toBe(VoucherType::CreditNote)->and($note->isPosted())->toBeTrue()
        ->and($note->voucher_number)->toBe($return->return_number)->and($note->reference_no)->toBe($invoice->invoice_number)
        ->and(($this->linesOf)($note))->toMatchArray([
            $this->sales->id => [(string) $return->taxable_total, '0.00'],   // no sales-returns account: it reduces sales
            $this->cgst->id => [(string) $return->cgst_total, '0.00'],
            $this->customer->id => ['0.00', (string) $return->grand_total],
        ])
        ->and($note->lines()->where('ledger_id', $this->customer->id)->value('bill_mode'))->toBe('source')
        ->and(bcadd(bcadd((string) $return->taxable_total, $tax, 2), (string) $return->round_off, 2))->toBe((string) $return->grand_total);

    // what the customer owes falls by the return once (the credit note against the bill), never again as money on account
    $position = app(Outstanding::class)->position($this->acme->id, $this->customer->id, Bill::RECEIVABLE);
    expect($position)->toMatchArray(['outstanding' => bcsub('1705.00', (string) $return->grand_total, 2), 'on_account' => '0.00'])
        ->and(BillAllocation::withoutGlobalScopes(Tenancy::SCOPES)->where('company_id', $this->acme->id)->count())->toBe(1);

    app(SalesPosting::class)->postReturn($return->id);
    Artisan::call('accounts:auto-post');
    expect(Voucher::withoutGlobalScopes(Tenancy::SCOPES)->where('source_type', SalesPosting::RETURN)->count())->toBe(1);
});

it('debits a return to the sales-returns account when one is set', function () {
    ($this->setUp)();
    ($this->rule)('sales_return', $this->salesReturns);
    ($this->switchOn)();
    $invoice = ($this->invoice)();
    $line = SalesInvoiceItem::query()->where('sales_invoice_id', $invoice->id)->where('item_name', 'Steel Wire 2mm')->firstOrFail();

    $return = ($this->do)(fn () => app(SalesReturnService::class)->create($invoice->fresh(), ['return_type' => 'return', 'reason' => 'Wrong gauge sent', 'lines' => [$line->id => '1']], $this->accounts), $this->accounts);
    approveDocument($this->acme, $return, $this->accounts, $this->approver);

    $note = app(SalesPosting::class)->madeFor(SalesPosting::RETURN, $return->id, 'post');
    expect(($this->linesOf)($note))->toHaveKey($this->salesReturns->id)->not->toHaveKey($this->sales->id);
});

// ---- who may do what ------------------------------------------------------------------------------------------------------------------

it('lets nobody enter, approve-route or reverse an automatic voucher by hand, and keeps the kinds off the approval screens', function () {
    $preview = ($this->do)(fn () => app(VoucherService::class)->preview(['voucher_type' => 'sales', 'location_id' => (string) $this->ahd->id, 'voucher_date' => '2026-10-12', 'lines' => []], $this->finance), $this->finance);
    expect($preview['errors'])->toHaveKey('voucher_type');

    expect(fn () => ($this->do)(fn () => app(VoucherService::class)->create(['voucher_type' => 'credit_note', 'location_id' => (string) $this->ahd->id, 'voucher_date' => '2026-10-12',
        'lines' => [['ledger_id' => (string) $this->customer->id, 'debit' => '10'], ['ledger_id' => (string) $this->sales->id, 'credit' => '10']]], $this->finance), $this->finance))
        ->toThrow(ValidationException::class);

    expect(DocumentType::SalesVoucher->isMadeBySystem())->toBeTrue()->and(DocumentType::CreditNoteVoucher->isMadeBySystem())->toBeTrue()
        ->and(DocumentType::Ledger->isMadeBySystem())->toBeFalse()
        ->and($this->finance->can('sales_voucher.create'))->toBeFalse()->and($this->finance->can('sales_voucher.view'))->toBeTrue()
        ->and($this->accounts->can('posting_rule.edit'))->toBeFalse()->and($this->bde->can('sales_voucher.view'))->toBeFalse();

    $this->actingAs($this->finance)->get('/accounts/vouchers/new/sales')->assertNotFound();
});

it('accepts only an approved, active account of the right kind for a rule, and a scope only for sales and returns', function () {
    $eligible = fn (string $rule) => ($this->rules)()->eligible($this->acme->id, $rule)->pluck('id')->all();

    expect($eligible('sales'))->toContain($this->sales->id)->not->toContain($this->cgst->id)->not->toContain($this->customer->id)->not->toContain($this->capital->id)
        ->and($eligible('output_cgst'))->toContain($this->cgst->id)->not->toContain($this->sales->id)
        ->and($eligible('round_off'))->toContain($this->roundOff->id);

    expect(fn () => ($this->rule)('sales', $this->customer))->toThrow(ValidationException::class)
        ->and(fn () => ($this->rule)('output_cgst', $this->sales))->toThrow(ValidationException::class)
        ->and(fn () => ($this->rule)('output_cgst', $this->cgst, $this->bolt->id))->toThrow(ValidationException::class)
        ->and(fn () => ($this->rule)('nonsense', $this->sales))->toThrow(ValidationException::class)
        ->and(fn () => ($this->do)(fn () => ($this->rules)()->save('sales', null, null, $this->sales->id, $this->accounts), $this->accounts))->toThrow(AuthorizationException::class);
});

// ---- the screens -----------------------------------------------------------------------------------------------------------------------

it('sets the accounts and the start on Automatic posting, lists what waits and posts it — for those who may', function () {
    $invoice = ($this->invoice)();

    inCompany($this->acme, fn () => Livewire::actingAs($this->finance)->test(AutomaticPosting::class)
        ->set('accounts.sales', (string) $this->sales->id)->set('accounts.output_cgst', (string) $this->cgst->id)
        ->set('accounts.output_sgst', (string) $this->sgst->id)->set('accounts.round_off', (string) $this->roundOff->id)
        ->set('accounts.output_igst', (string) $this->customer->id)   // not an account a rule may name
        ->call('saveAccounts')->assertHasErrors('accounts.output_igst')
        ->set('accounts.output_igst', '')->call('saveAccounts')->assertHasNoErrors()
        ->set('startOn', '2026-03-01')->call('saveStart')->assertHasErrors('startOn')
        ->set('startOn', '2026-10-01')->call('saveStart')->assertHasNoErrors()
        ->assertSee($invoice->invoice_number)->assertSee('Ready')
        ->call('postAll')->assertSee('Posted 1 invoice'));

    expect(($this->voucherOf)($invoice)?->isPosted())->toBeTrue()
        ->and(($this->rules)()->rules($this->acme->id)->pluck('rule')->sort()->values()->all())->toBe(['output_cgst', 'output_sgst', 'round_off', 'sales']);

    // an exception for one item group
    $group = itemGroupId($this->acme, 'WIR', 'Wire');
    inCompany($this->acme, fn () => Livewire::actingAs($this->finance)->test(AutomaticPosting::class)
        ->set('exRule', 'sales')->set('exScope', 'item_group')->set('exGroup', (string) $group)->set('exLedger', (string) $this->salesWire->id)
        ->call('addException')->assertHasNoErrors()->assertSee('Sales – wire'));
    expect(($this->rules)()->resolver($this->acme->id)('sales', null))->toBe($this->sales->id);

    // Accounts sees it and changes nothing; a salesperson does not open it
    inCompany($this->acme, fn () => Livewire::actingAs($this->accounts)->test(AutomaticPosting::class)->assertSee('Sales')->call('saveStart')->assertForbidden());
    inCompany($this->acme, fn () => Livewire::actingAs($this->bde)->test(AutomaticPosting::class)->assertForbidden());
});

it('links an invoice to its voucher for those who may open it, and the voucher back to its invoice', function () {
    ($this->setUp)();
    ($this->switchOn)();
    $invoice = ($this->invoice)();
    $voucher = ($this->voucherOf)($invoice);

    inCompany($this->acme, fn () => Livewire::actingAs($this->accounts)->test(SalesInvoiceShow::class, ['invoice' => $invoice->fresh()])
        ->assertSeeHtml('data-in-books')->assertSeeHtml(route('accounts.vouchers.show', $voucher->id)));
    inCompany($this->acme, fn () => Livewire::actingAs($this->bde)->test(SalesInvoiceShow::class, ['invoice' => $invoice->fresh()])
        ->assertDontSeeHtml('data-in-books'));

    inCompany($this->acme, fn () => Livewire::actingAs($this->accounts)->test(VoucherShow::class, ['voucher' => $voucher])
        ->assertSee('made automatically')->assertSeeHtml(route('sales.invoices.show', $invoice->id)));
});

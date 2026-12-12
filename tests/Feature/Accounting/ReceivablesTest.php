<?php

use App\Models\User;
use App\Modules\Accounting\Http\Livewire\OutstandingList;
use App\Modules\Accounting\Http\Livewire\PartyOutstanding;
use App\Modules\Accounting\Http\Livewire\VoucherForm;
use App\Modules\Accounting\Mail\CollectionLetterMail;
use App\Modules\Accounting\Models\Bill;
use App\Modules\Accounting\Models\BillAllocation;
use App\Modules\Accounting\Models\CollectionLetter;
use App\Modules\Accounting\Models\Voucher;
use App\Modules\Accounting\Notifications\BillsOverdueNotification;
use App\Modules\Accounting\Services\BillBook;
use App\Modules\Accounting\Services\CollectionNotices;
use App\Modules\Accounting\Services\FinancialYears;
use App\Modules\Accounting\Services\Outstanding;
use App\Modules\Accounting\Services\VoucherService;
use App\Modules\CRM\Exceptions\FieldRuleException;
use App\Modules\Masters\Models\Ledger;
use App\Modules\Reports\Services\ReportCatalog;
use App\Modules\Reports\Support\ReportInput;
use App\Modules\Sales\Models\SalesInvoice;
use App\Modules\Sales\Models\SalesInvoiceItem;
use App\Modules\Sales\Services\CreditCheck;
use App\Modules\Sales\Services\SalesOrderService;
use App\Modules\Sales\Services\SalesReturnService;
use App\Modules\Shared\Exceptions\ApprovalStateException;
use App\Modules\Shared\Models\Scopes\Tenancy;
use App\Modules\Shared\Services\ApprovalService;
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
 * A2 — receivables and payables bill by bill. Every invoice made once the books have begun is a bill; a receipt or payment is set against bills it names or
 * the oldest first (or left on account) when it is posted; a reversal undoes it; an approved return is a credit note against its invoice's bill; money on
 * account is set against bills later (and undone with a reason). Outstanding, ageing and the credit check read the bills.
 *
 * Each invoice here: 10 bolts at ₹125.50 and 2.5 kg of wire at ₹80, ₹1,705.00 with GST, due 30 days after it is made.
 */

beforeEach(function () {
    Carbon::setTestNow('2026-10-12 09:30:00');
    Notification::fake();
    Mail::fake();

    $this->acme = makeCompany('ACME', ['state_code' => '24', 'gstin' => gstinFor('24', 'ABCDE1234F'), 'pan' => 'ABCDE1234F']);
    seedDefaults($this->acme);
    $this->ahd = makeLocation($this->acme, 'AHD', ['state_code' => '24']);
    $this->srt = makeLocation($this->acme, 'SRT', ['state_code' => '24']);

    $this->accounts = makeUser(['Accounts User'], [$this->acme]);
    $this->finance = makeUser(['Finance Controller'], [$this->acme]);
    $this->srtAccounts = makeUser(['Accounts User'], [$this->acme], [$this->srt]);
    $this->manager = makeUser(['Sales Manager'], [$this->acme]);
    $this->bde = makeUser(['BDE / Field Salesperson'], [$this->acme], [$this->ahd]);
    $this->approver = makeUser(['Approver'], [$this->acme]);
    makeTeam($this->acme, $this->manager, [$this->bde]);

    $this->customer = makeCustomer($this->acme, 'Shree Ganesh Industries', ['credit_limit' => '5000', 'credit_days' => '30', 'email' => 'accounts@shreeganesh.test']);
    $this->other = makeCustomer($this->acme, 'Mahavir Traders', ['credit_days' => '15']);
    $this->bolt = makeUsableItem($this->acme);
    $this->wire = makeUsableItem($this->acme, 'Steel Wire 2mm', ['base_unit_id' => (string) unitId($this->acme, 'KG'), 'gst_rate' => '12']);
    makeStandardRate($this->acme, $this->bolt, $this->ahd, '125.50');
    makeStandardRate($this->acme, $this->wire, $this->ahd, '80');

    $ledger = fn (string $type, string $name, array $more = []) => makeLedger($this->acme, $this->accounts, $type, ['ledger' => ['name' => $name] + $more], true);
    $this->bank = $ledger('bank', 'HDFC Current');
    $this->supplier = $ledger('supplier', 'Ahmedabad Steel', ['credit_days' => '45']);
    $this->purchases = $ledger('expense', 'Purchases');
    $this->capital = makeLedger($this->acme, $this->accounts, 'general', ['ledger' => ['name' => 'Share Capital', 'account_group_id' => (string) groupId($this->acme, '2100')]], true);

    $this->start = app(FinancialYears::class)->firstChoices($this->acme->id)[0]['starts_on'];   // 2026-04-01
    inCompany($this->acme, fn () => app(FinancialYears::class)->open($this->acme->id, $this->accounts, $this->start));

    $this->do = function (callable $step, ?User $as = null) {
        return inCompany($this->acme, function () use ($step, $as) {
            $as && Auth::setUser($as);
            app(TenantContext::class)->flush();

            return $step();
        });
    };
    // an approved order of the BDE's for a customer — its invoice is made on approval
    $this->invoice = function (?Ledger $customer = null): SalesInvoice {
        $customer ??= $this->customer;
        $deal = approveDocument($this->acme, makeDeal($this->acme, $this->bde, makeLead($this->acme, $this->bde, $this->ahd, [], [lineRow($this->bolt, '10', ''), lineRow($this->wire, '2.5', '')]),
            ['customer_ledger_id' => (string) $customer->id]), $this->bde, $this->approver);

        return makeSalesOrder($this->acme, $this->bde, $deal, $customer, [], null, 'approved', $this->approver)->invoice;
    };
    $this->billOf = fn (SalesInvoice $i) => Bill::withoutGlobalScopes(Tenancy::SCOPES)->where('sales_invoice_id', $i->id)->firstOrFail();
    $this->make = fn (array $input, ?User $by = null) => ($this->do)(fn () => app(VoucherService::class)->create($input + ['location_id' => (string) $this->ahd->id, 'voucher_date' => now()->toDateString()], $by ?? $this->accounts), $by ?? $this->accounts);
    $this->preview = fn (array $input) => ($this->do)(fn () => app(VoucherService::class)->preview($input + ['location_id' => (string) $this->ahd->id, 'voucher_date' => now()->toDateString()], $this->accounts), $this->accounts)['errors'];
    $this->post = fn (Voucher $v) => approveDocument($this->acme, $v, $this->accounts, $this->finance);
    $this->receipt = fn (string $amount, array $bill = [], ?Ledger $customer = null) => [
        'voucher_type' => 'receipt', 'head_ledger_id' => (string) $this->bank->id, 'reference_no' => 'UTR '.$amount,
        'lines' => [['ledger_id' => (string) ($customer ?? $this->customer)->id, 'amount' => $amount] + $bill],
    ];
    $this->position = fn (?Ledger $party = null, string $side = Bill::RECEIVABLE, ?array $reach = null) => app(Outstanding::class)->position($this->acme->id, ($party ?? $this->customer)->id, $side, null, $reach);
    $this->allocations = fn () => BillAllocation::withoutGlobalScopes(Tenancy::SCOPES)->where('company_id', $this->acme->id);
});

afterEach(fn () => Carbon::setTestNow());

// ---- bills from invoices -------------------------------------------------------------------------------------------------------------

it('makes a bill of every invoice once the books have begun — once — and cancels it with the invoice', function () {
    $invoice = ($this->invoice)();
    $bill = ($this->billOf)($invoice);

    expect($bill->side)->toBe(Bill::RECEIVABLE)->and($bill->ledger_id)->toBe($this->customer->id)->and($bill->location_id)->toBe($this->ahd->id)
        ->and($bill->bill_number)->toBe($invoice->invoice_number)->and((string) $bill->amount)->toBe('1705.00')
        ->and($bill->bill_date->toDateString())->toBe('2026-10-12')->and($bill->due_date->toDateString())->toBe('2026-11-11')
        ->and($bill->salesperson_id)->toBe($this->bde->id)->and($bill->is_opening)->toBeFalse()->and($bill->originLabel())->toBe('Sales invoice')
        ->and(($this->position)())->toMatchArray(['outstanding' => '1705.00', 'overdue' => '0.00', 'on_account' => '0.00', 'net' => '1705.00']);

    // asked again (the sweep, the event replayed): still one bill
    ($this->do)(fn () => app(BillBook::class)->syncInvoice($invoice->id));
    Artisan::call('accounts:sync-bills');
    expect(Bill::withoutGlobalScopes(Tenancy::SCOPES)->where('sales_invoice_id', $invoice->id)->count())->toBe(1);

    // a bill never changes its facts and is never deleted
    expect(fn () => $bill->fresh()->forceFill(['amount' => '1'])->save())->toThrow(LogicException::class)
        ->and(fn () => $bill->fresh()->delete())->toThrow(LogicException::class);

    ($this->do)(fn () => app(SalesOrderService::class)->cancel($invoice->order->fresh(), 'Customer withdrew', $this->manager), $this->manager);

    expect($bill->fresh()->isCancelled())->toBeTrue()->and(($this->position)()['outstanding'])->toBe('0.00');
});

it('makes no bill of an invoice dated before the books begin, and the sweep makes the ones missed', function () {
    $invoice = ($this->invoice)();
    DB::table('bills')->where('sales_invoice_id', $invoice->id)->delete();   // as if made before A2 (or the event was lost)

    expect(Artisan::call('accounts:sync-bills'))->toBe(0)->and(Bill::withoutGlobalScopes(Tenancy::SCOPES)->where('sales_invoice_id', $invoice->id)->count())->toBe(1);

    DB::table('bills')->where('sales_invoice_id', $invoice->id)->delete();
    DB::table('sales_invoices')->where('id', $invoice->id)->update(['invoice_date' => '2026-03-31']);   // before the books begin
    Artisan::call('accounts:sync-bills');

    expect(Bill::withoutGlobalScopes(Tenancy::SCOPES)->where('sales_invoice_id', $invoice->id)->count())->toBe(0);
});

// ---- receipts against bills ----------------------------------------------------------------------------------------------------------

it('sets a receipt against the oldest bills first when it is posted, and keeps what is left on account', function () {
    $first = ($this->invoice)();
    Carbon::setTestNow('2026-10-20 10:00:00');
    $second = ($this->invoice)();

    $v = ($this->make)(($this->receipt)('2000'));
    expect(($this->allocations)()->count())->toBe(0);   // nothing until it is posted

    ($this->post)($v);

    expect((string) ($this->billOf)($first)->allocations()->sum('amount'))->toBe('1705.00')
        ->and((string) ($this->billOf)($second)->allocations()->sum('amount'))->toBe('295.00')
        ->and(($this->allocations)()->pluck('kind')->unique()->all())->toBe(['oldest'])
        ->and(($this->position)())->toMatchArray(['outstanding' => '1410.00', 'on_account' => '0.00', 'net' => '1410.00']);

    ($this->post)(($this->make)(($this->receipt)('1500')));

    expect(($this->position)())->toMatchArray(['outstanding' => '0.00', 'on_account' => '90.00', 'net' => '-90.00'])
        ->and(($this->position)()['money'])->toHaveCount(1);
});

it('sets a receipt against the bills it names, never beyond what is due or the line, and only the party’s own open bills', function () {
    $first = ($this->invoice)();
    $second = ($this->invoice)();
    $foreign = ($this->invoice)($this->other);
    [$a, $b, $c] = [($this->billOf)($first), ($this->billOf)($second), ($this->billOf)($foreign)];

    $named = fn (string $amount, array $bills) => ($this->preview)(($this->receipt)($amount, ['bill_mode' => 'named', 'bills' => $bills]));

    expect($named('1000', [$b->id => '1800']))->toHaveKey('lines.0.bills')                       // more than is due on it
        ->and($named('1000', [$a->id => '600', $b->id => '600']))->toHaveKey('lines.0.bills')      // more than the line
        ->and($named('1000', [$c->id => '500']))->toHaveKey('lines.0.bills')                       // another customer's bill
        ->and($named('1000', []))->toHaveKey('lines.0.bills')                                       // named, but nothing named
        ->and($named('1000', [$b->id => 'abc']))->toHaveKey('lines.0.bills')
        ->and($named('1000', [$b->id => '1000']))->toBe([]);

    ($this->post)(($this->make)(($this->receipt)('1200', ['bill_mode' => 'named', 'bills' => [$b->id => '1000']])));

    expect($a->allocations()->count())->toBe(0)->and((string) $b->allocations()->sum('amount'))->toBe('1000.00')
        ->and(($this->allocations)()->value('kind'))->toBe('named')
        ->and(($this->position)())->toMatchArray(['outstanding' => '2410.00', 'on_account' => '200.00', 'net' => '2210.00']);   // the ₹200 left over stays on account
});

it('keeps a bill named by a voucher waiting for approval from being named again beyond what is left', function () {
    $bill = ($this->billOf)(($this->invoice)());
    $pending = ($this->make)(($this->receipt)('1500', ['bill_mode' => 'named', 'bills' => [$bill->id => '1500']]));
    ($this->do)(fn () => app(ApprovalService::class)->submit($pending, $this->accounts), $this->accounts);

    $named = fn (string $amount) => ($this->preview)(($this->receipt)($amount, ['bill_mode' => 'named', 'bills' => [$bill->id => $amount]]));

    expect($named('300')['lines.0.bills'] ?? '')->toContain('205.00')->and($named('205'))->toBe([]);

    // a draft reserves nothing, but at submission it is checked again under the party's lock
    $draft = ($this->make)(($this->receipt)('205', ['bill_mode' => 'named', 'bills' => [$bill->id => '205']]));
    $late = ($this->make)(($this->receipt)('205', ['bill_mode' => 'named', 'bills' => [$bill->id => '205']]));
    ($this->do)(fn () => app(ApprovalService::class)->submit($draft, $this->accounts), $this->accounts);

    expect(fn () => ($this->do)(fn () => app(ApprovalService::class)->submit($late->fresh(), $this->accounts), $this->accounts))->toThrow(ApprovalStateException::class, 'cannot take');
});

it('undoes what a receipt set against bills when it is reversed: the bills are due again', function () {
    $invoice = ($this->invoice)();
    $v = ($this->post)(($this->make)(($this->receipt)('1000')));

    expect(($this->position)()['outstanding'])->toBe('705.00');

    $reversal = ($this->do)(fn () => app(VoucherService::class)->reverse($v, now()->toDateString(), 'Cheque bounced', $this->accounts), $this->accounts);
    ($this->post)($reversal);

    expect(($this->position)())->toMatchArray(['outstanding' => '1705.00', 'on_account' => '0.00'])
        ->and(($this->allocations)()->where('kind', 'undone')->sum('amount'))->toBe('-1000.00')
        ->and(($this->allocations)()->where('kind', 'undone')->value('undoes_id'))->toBe(($this->allocations)()->where('kind', 'oldest')->value('id'));
});

it('sets an approved return against its invoice’s bill as a credit note, once', function () {
    $invoice = ($this->invoice)();
    $boltLine = SalesInvoiceItem::query()->where('sales_invoice_id', $invoice->id)->where('item_name', 'MS Hex Bolt M10')->firstOrFail();
    $return = ($this->do)(fn () => app(SalesReturnService::class)->create($invoice->fresh(), ['return_type' => 'return', 'reason' => 'Damaged in transit', 'lines' => [$boltLine->id => '4']], $this->accounts), $this->accounts);
    approveDocument($this->acme, $return, $this->accounts, $this->approver);

    $credit = ($this->allocations)()->where('kind', 'credit_note')->get();

    expect($credit)->toHaveCount(1)->and((string) $credit[0]->amount)->toBe((string) $return->fresh()->grand_total)->and($credit[0]->sales_return_id)->toBe($return->id)
        ->and(($this->position)()['outstanding'])->toBe(bcsub('1705.00', (string) $return->fresh()->grand_total, 2));

    ($this->do)(fn () => app(BillBook::class)->applyReturn($return->id));
    Artisan::call('accounts:sync-bills');
    expect(($this->allocations)()->where('kind', 'credit_note')->count())->toBe(1);
});

// ---- money on account, set against bills later, undone with a reason ---------------------------------------------------------------

it('sets money on account against bills later — named or oldest first — and undoes it with a reason, for those who may', function () {
    $a = ($this->billOf)(($this->invoice)());
    $b = ($this->billOf)(($this->invoice)());
    $v = ($this->post)(($this->make)(($this->receipt)('2000', ['bill_mode' => 'on_account'])));
    $line = $v->lines()->where('ledger_id', $this->customer->id)->value('id');
    $book = app(BillBook::class);

    expect(($this->position)())->toMatchArray(['outstanding' => '3410.00', 'on_account' => '2000.00']);

    // the BDE may not; more than is on account is refused; a typo is refused
    expect(fn () => ($this->do)(fn () => $book->settle($this->customer->id, 'line', $line, [$b->id => '500'], $this->bde), $this->bde))->toThrow(AuthorizationException::class)
        ->and(fn () => ($this->do)(fn () => $book->settle($this->customer->id, 'line', $line, [$a->id => '1705', $b->id => '400'], $this->accounts), $this->accounts))->toThrow(FieldRuleException::class)
        ->and(fn () => ($this->do)(fn () => $book->settle($this->customer->id, 'line', $line, [$b->id => '5OO'], $this->accounts), $this->accounts))->toThrow(ValidationException::class);

    ($this->do)(fn () => $book->settle($this->customer->id, 'line', $line, [$b->id => '500'], $this->accounts), $this->accounts);
    expect((string) $b->allocations()->sum('amount'))->toBe('500.00')->and(($this->position)()['on_account'])->toBe('1500.00');

    $total = ($this->do)(fn () => $book->settleOldestFirst($this->customer->id, $this->accounts), $this->accounts);
    expect($total)->toBe('1500.00')->and((string) $a->allocations()->sum('amount'))->toBe('1500.00')->and(($this->position)())->toMatchArray(['outstanding' => '1410.00', 'on_account' => '0.00']);

    $settled = ($this->allocations)()->where('bill_id', $b->id)->firstOrFail();
    expect(fn () => ($this->do)(fn () => $book->undo($settled->id, 'no', $this->accounts), $this->accounts))->toThrow(ValidationException::class);

    ($this->do)(fn () => $book->undo($settled->id, 'Set against the wrong bill', $this->accounts), $this->accounts);

    expect((string) $b->allocations()->sum('amount'))->toBe('0.00')->and(($this->position)()['on_account'])->toBe('500.00')
        ->and(fn () => ($this->do)(fn () => $book->undo($settled->id, 'Again, by mistake', $this->accounts), $this->accounts))->toThrow(FieldRuleException::class)
        ->and(fn () => $settled->fresh()->forceFill(['amount' => '1'])->save())->toThrow(LogicException::class);
});

it('keeps a person to the bills and money of their own branches', function () {
    $bill = ($this->billOf)(($this->invoice)());   // at Ahmedabad
    $v = ($this->post)(($this->make)(($this->receipt)('500', ['bill_mode' => 'on_account'])));
    $line = $v->lines()->where('ledger_id', $this->customer->id)->value('id');

    $reach = app(TenantContext::class)->accessibleLocationIdsFor($this->srtAccounts, $this->acme->id);
    expect(($this->position)(null, Bill::RECEIVABLE, $reach))->toMatchArray(['outstanding' => '0.00', 'on_account' => '0.00'])
        ->and(fn () => ($this->do)(fn () => app(BillBook::class)->settle($this->customer->id, 'line', $line, [$bill->id => '100'], $this->srtAccounts), $this->srtAccounts))->toThrow(FieldRuleException::class);
});

// ---- opening bills and what we owe suppliers -----------------------------------------------------------------------------------------

it('enters opening bills where the books begin and a supplier’s bill on a journal; a payment goes to the oldest', function () {
    ($this->post)(($this->make)(['voucher_type' => 'opening', 'voucher_date' => $this->start, 'narration' => 'Brought forward', 'lines' => [
        ['ledger_id' => (string) $this->customer->id, 'debit' => '7000', 'bill_mode' => 'new', 'bill_reference' => 'OB/0412', 'bill_date' => '2026-03-01'],
        ['ledger_id' => (string) $this->supplier->id, 'credit' => '4000', 'bill_mode' => 'new', 'bill_reference' => 'AST/1187', 'bill_date' => '2026-03-10', 'bill_due_date' => '2026-04-10'],
        ['ledger_id' => (string) $this->capital->id, 'credit' => '3000'],
    ]]));
    ($this->post)(($this->make)(['voucher_type' => 'journal', 'narration' => 'Purchase bill', 'lines' => [
        ['ledger_id' => (string) $this->purchases->id, 'debit' => '2500'],
        ['ledger_id' => (string) $this->supplier->id, 'credit' => '2500', 'bill_mode' => 'new', 'bill_reference' => 'AST/1301'],
    ]]));

    $bills = Bill::withoutGlobalScopes(Tenancy::SCOPES)->where('company_id', $this->acme->id)->orderBy('id')->get();
    expect($bills->map(fn (Bill $b) => [$b->side, $b->bill_number, $b->bill_date->toDateString(), $b->due_date->toDateString(), (string) $b->amount, $b->is_opening])->all())->toBe([
        [Bill::RECEIVABLE, 'OB/0412', '2026-03-01', '2026-03-31', '7000.00', true],    // 30 credit days
        [Bill::PAYABLE, 'AST/1187', '2026-03-10', '2026-04-10', '4000.00', true],
        [Bill::PAYABLE, 'AST/1301', '2026-10-12', '2026-11-26', '2500.00', false],     // 45 credit days
    ]);

    ($this->post)(($this->make)(['voucher_type' => 'payment', 'head_ledger_id' => (string) $this->bank->id, 'lines' => [['ledger_id' => (string) $this->supplier->id, 'amount' => '5000']]]));

    expect(($this->position)($this->supplier, Bill::PAYABLE))->toMatchArray(['outstanding' => '1500.00', 'overdue' => '0.00', 'net' => '1500.00'])
        ->and(($this->position)())->toMatchArray(['outstanding' => '7000.00', 'overdue' => '7000.00']);

    // an opening voucher can only leave an advance on account, and a bill number is the party's once
    expect(($this->preview)(['voucher_type' => 'opening', 'voucher_date' => $this->start, 'lines' => [['ledger_id' => (string) $this->customer->id, 'credit' => '10', 'bill_mode' => 'oldest'], ['ledger_id' => (string) $this->capital->id, 'debit' => '10']]]))->toHaveKey('lines.0.bill_mode')
        ->and(($this->preview)(['voucher_type' => 'journal', 'lines' => [['ledger_id' => (string) $this->purchases->id, 'debit' => '10'], ['ledger_id' => (string) $this->supplier->id, 'credit' => '10', 'bill_mode' => 'new', 'bill_reference' => 'AST/1301']]]))->toHaveKey('lines.1.bill_reference');
});

// ---- the credit check reads the bills ------------------------------------------------------------------------------------------------

it('reads what a customer already owes from their bills once the books have begun', function () {
    $invoice = ($this->invoice)();
    $credit = app(CreditCheck::class);

    expect($credit->readsBills($this->acme->id))->toBeTrue()->and($credit->exposureOf($this->customer->fresh()))->toBe('1705.00');

    ($this->post)(($this->make)(($this->receipt)('1000')));
    expect($credit->exposureOf($this->customer->fresh()))->toBe('705.00');

    ($this->post)(($this->make)(($this->receipt)('2000')));
    expect($credit->exposureOf($this->customer->fresh()))->toBe('0.00');   // money on account does not make it negative

    // a company whose books have not begun keeps the old rule (orders within the credit days)
    $beta = makeCompany('BETA');
    expect($credit->readsBills($beta->id))->toBeFalse();
});

// ---- screens ---------------------------------------------------------------------------------------------------------------------------

it('lists what customers owe, aged, and suppliers’ bills only to those who see the books', function () {
    ($this->invoice)();
    Carbon::setTestNow('2026-12-20 10:00:00');   // 39 days overdue
    ($this->invoice)($this->other);

    inCompany($this->acme, fn () => Livewire::actingAs($this->accounts)->test(OutstandingList::class)
        ->assertSee('Shree Ganesh Industries')->assertSee('Mahavir Traders')->assertSee('3,410.00')->assertSeeHtml('wire:key="os-'.$this->customer->id.'"')
        ->assertSee('We owe suppliers')
        ->set('overdueOnly', true)->assertSeeHtml('wire:key="os-'.$this->customer->id.'"')->assertDontSeeHtml('wire:key="os-'.$this->other->id.'"'));

    inCompany($this->acme, fn () => Livewire::actingAs($this->manager)->test(OutstandingList::class)->assertSee('Shree Ganesh Industries')->assertDontSee('We owe suppliers')
        ->set('side', 'payable')->assertSet('side', 'receivable'));

    inCompany($this->acme, fn () => Livewire::actingAs($this->bde)->test(OutstandingList::class)->assertForbidden());
});

it('sets money against bills and undoes it on a party’s page, and makes the statement as a PDF or an e-mail', function () {
    $bill = ($this->billOf)(($this->invoice)());
    $v = ($this->post)(($this->make)(($this->receipt)('1000', ['bill_mode' => 'on_account'])));
    $line = (int) $v->lines()->where('ledger_id', $this->customer->id)->value('id');

    $page = inCompany($this->acme, fn () => Livewire::actingAs($this->accounts)->test(PartyOutstanding::class, ['party' => $this->customer])
        ->assertSee($bill->bill_number)->assertSee('1,705.00')->assertSeeHtml('wire:click="startSettle(')
        ->call('startSettle', 'line', $line)->call('fillSettle')->assertSet('amounts', [(string) $bill->id => '1000.00'])
        ->call('saveSettle')->assertHasNoErrors()->assertSee('705.00'));

    $allocation = ($this->allocations)()->where('kind', 'settled')->firstOrFail();
    inCompany($this->acme, fn () => $page->call('askUndo', $allocation->id)->set('undoReason', 'Wrong customer’s cheque')->call('saveUndo')->assertHasNoErrors());
    expect(($this->position)()['on_account'])->toBe('1000.00');

    // a Sales Manager sees the page and may send the letter, but may not settle
    inCompany($this->acme, fn () => Livewire::actingAs($this->manager)->test(PartyOutstanding::class, ['party' => $this->customer])->assertDontSeeHtml('wire:click="startSettle(')
        ->call('startSettle', 'line', $line)->assertForbidden());

    inCompany($this->acme, fn () => Livewire::actingAs($this->manager)->test(PartyOutstanding::class, ['party' => $this->customer])
        ->call('startLetter')->set('letterNote', 'Kindly arrange the payment this week.')->call('sendLetter')->assertHasNoErrors()->assertSee('accounts@shreeganesh.test'));
    Mail::assertSent(CollectionLetterMail::class, fn (CollectionLetterMail $m) => $m->hasTo('accounts@shreeganesh.test'));

    $this->actingAs($this->manager);
    inCompany($this->acme, fn () => $this->get(route('accounts.outstanding.letter', $this->customer->id))->assertOk()->assertHeader('Content-Type', 'application/pdf'));
    expect(CollectionLetter::withoutGlobalScopes(Tenancy::SCOPES)->where('ledger_id', $this->customer->id)->pluck('channel')->sort()->values()->all())->toBe(['email', 'pdf']);

    // a supplier has no statement here; the BDE has no page
    inCompany($this->acme, fn () => $this->get(route('accounts.outstanding.letter', $this->supplier->id))->assertNotFound());
    $this->actingAs($this->bde);
    inCompany($this->acme, fn () => $this->get(route('accounts.outstanding.show', $this->customer->id))->assertForbidden());
});

it('offers a receipt line the customer’s open bills and fills them oldest first', function () {
    $a = ($this->billOf)(($this->invoice)());
    $b = ($this->billOf)(($this->invoice)());

    inCompany($this->acme, function () use ($a, $b) {
        $form = Livewire::actingAs($this->accounts)->test(VoucherForm::class, ['type' => 'receipt'])
            ->set('headLedgerId', (string) $this->bank->id)
            ->call('pickLedger', 0, $this->customer->id)->set('rows.0.amount', '2000')
            ->set('rows.0.bill_mode', 'named')->assertSee($a->bill_number)->assertSee($b->bill_number)
            ->call('fillOldest', 0);

        expect($form->get('rows')[0]['bills'])->toBe([(string) $a->id => '1705.00', (string) $b->id => '295.00']);
    });
});

// ---- reports and reminders -----------------------------------------------------------------------------------------------------------

it('ages receivables and payables, lists open bills and the payment history in reports, at the person’s branches', function () {
    ($this->invoice)();
    Carbon::setTestNow('2026-11-30 10:00:00');
    ($this->invoice)();
    ($this->post)(($this->make)(($this->receipt)('500')));
    Carbon::setTestNow('2026-12-20 10:00:00');

    $run = fn (User $user, string $key, array $filters = []) => inCompany($this->acme, function () use ($user, $key, $filters) {
        Auth::setUser($user);
        $report = app(ReportCatalog::class)->find($key);

        return $report->collection(ReportInput::resolve($report, $filters, $user), $user)
            ?? $report->query(ReportInput::resolve($report, $filters, $user), $user)->get();
    });

    $ageing = $run($this->accounts, 'receivables-ageing')->first();
    expect($ageing->d60)->toBe('1205.00')->and($ageing->not_due)->toBe('1705.00')->and($ageing->net)->toBe('2910.00');   // the first, less ₹500, is 39 days overdue

    expect($run($this->accounts, 'bills-outstanding'))->toHaveCount(2)
        ->and($run($this->accounts, 'bill-settlements', ['from' => '2026-11-01', 'to' => '2026-12-31']))->toHaveCount(1)
        ->and($run($this->srtAccounts, 'bills-outstanding'))->toHaveCount(0)
        ->and(app(ReportCatalog::class)->find('payables-ageing')->canRun($this->manager))->toBeFalse()
        ->and(app(ReportCatalog::class)->find('receivables-ageing')->canRun($this->manager))->toBeTrue()
        ->and(app(ReportCatalog::class)->find('receivables-ageing')->canRun($this->bde))->toBeFalse();

    // a Sales Manager asking for suppliers' bills gets customers' bills
    expect($run($this->manager, 'bills-outstanding', ['choice' => 'payable'])->pluck('ledger_id')->unique()->all())->toBe([$this->customer->id]);
});

it('tells the salesperson once about a customer’s invoice that fell due unpaid', function () {
    ($this->invoice)();
    $notices = app(CollectionNotices::class);

    expect($notices->run(Carbon::parse('2026-11-10 08:30')))->toBe(0);   // not due yet

    expect($notices->run(Carbon::parse('2026-11-12 08:30')))->toBe(1)->and($notices->run(Carbon::parse('2026-11-13 08:30')))->toBe(0);
    Notification::assertSentToTimes($this->bde, BillsOverdueNotification::class, 1);
});

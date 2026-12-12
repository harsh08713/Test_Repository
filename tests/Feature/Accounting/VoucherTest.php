<?php

use App\Models\User;
use App\Modules\Accounting\Http\Livewire\BookControls;
use App\Modules\Accounting\Http\Livewire\VoucherForm;
use App\Modules\Accounting\Http\Livewire\VoucherList;
use App\Modules\Accounting\Http\Livewire\VoucherShow;
use App\Modules\Accounting\Models\LedgerEntry;
use App\Modules\Accounting\Models\Voucher;
use App\Modules\Accounting\Services\BookFigures;
use App\Modules\Accounting\Services\BookLocks;
use App\Modules\Accounting\Services\FinancialYears;
use App\Modules\Accounting\Services\LedgerFreezes;
use App\Modules\Accounting\Services\VoucherPoster;
use App\Modules\Accounting\Services\VoucherService;
use App\Modules\CRM\Exceptions\FieldRuleException;
use App\Modules\Reports\Services\ReportCatalog;
use App\Modules\Reports\Support\ReportInput;
use App\Modules\Shared\Exceptions\ApprovalStateException;
use App\Modules\Shared\Models\Scopes\Tenancy;
use App\Modules\Shared\Services\ApprovalService;
use App\Modules\Shared\Tenancy\TenantContext;
use Carbon\Carbon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

/*
 * A1 — the books of account: vouchers balance by construction, reach the books only when approved, once; a posted voucher is put right by a reversal; locks,
 * freezes and the financial year stop what may not be posted; the trial balance, ledger statement and day book come from the posted entries only.
 */

beforeEach(function () {
    $this->acme = makeCompany('ACME', ['state_code' => '24', 'gstin' => gstinFor('24', 'ABCDE1234F'), 'pan' => 'ABCDE1234F']);
    seedDefaults($this->acme);
    $this->ahd = makeLocation($this->acme, 'AHD', ['state_code' => '24']);
    $this->srt = makeLocation($this->acme, 'SRT', ['state_code' => '24']);

    $this->accounts = makeUser(['Accounts User'], [$this->acme]);
    $this->finance = makeUser(['Finance Controller'], [$this->acme]);
    $this->ahdAccounts = makeUser(['Accounts User'], [$this->acme], [$this->ahd]);
    $this->bde = makeUser(['BDE / Field Salesperson'], [$this->acme]);

    $ledger = fn (string $type, string $name, ?string $group = null) => makeLedger($this->acme, $this->accounts, $type,
        ['ledger' => ['name' => $name] + ($group ? ['account_group_id' => (string) groupId($this->acme, $group)] : [])], true);

    $this->bank = $ledger('bank', 'HDFC Current');
    $this->cash = $ledger('cash', 'Cash in Hand');
    $this->supplier = $ledger('supplier', 'Ahmedabad Steel');
    $this->customer = $ledger('customer', 'Shree Ganesh');
    $this->rent = $ledger('expense', 'Office Rent');
    $this->capital = $ledger('general', 'Share Capital', '2100');

    $this->start = app(FinancialYears::class)->firstChoices($this->acme->id)[0]['starts_on'];
    inCompany($this->acme, fn () => app(FinancialYears::class)->open($this->acme->id, $this->accounts, $this->start));

    $this->as = function (User $user, callable $step) {
        return inCompany($this->acme, function () use ($user, $step) {
            Auth::setUser($user);
            app(TenantContext::class)->flush();

            return $step();
        });
    };
    $this->make = fn (array $input, ?User $by = null) => ($this->as)($by ?? $this->accounts, fn () => app(VoucherService::class)->create($input + ['location_id' => (string) $this->ahd->id, 'voucher_date' => now()->toDateString()], $by ?? $this->accounts));
    $this->preview = fn (array $input, ?User $by = null) => ($this->as)($by ?? $this->accounts, fn () => app(VoucherService::class)->preview($input + ['location_id' => (string) $this->ahd->id, 'voucher_date' => now()->toDateString()], $by ?? $this->accounts))['errors'];
    $this->approve = fn (Voucher $v) => approveDocument($this->acme, $v, $this->accounts, $this->finance);
    $this->payment = fn (array $more = []) => ($this->make)([
        'voucher_type' => 'payment', 'head_ledger_id' => (string) $this->bank->id, 'reference_no' => 'CHQ 104512',
        'lines' => [['ledger_id' => (string) $this->supplier->id, 'amount' => '5000'], ['ledger_id' => (string) $this->rent->id, 'amount' => '1,200.50']],
    ] + $more);
    $this->entries = fn () => LedgerEntry::withoutGlobalScopes(Tenancy::SCOPES)->where('company_id', $this->acme->id);
});

it('posts an approved payment once: the bank credited, the accounts paid debited, the books balanced', function () {
    $v = ($this->payment)();

    expect($v->voucher_number)->toStartWith('PV/AHD/')->and((string) $v->total_amount)->toBe('6200.50')->and($v->isPosted())->toBeFalse()
        ->and($v->lines()->get()->map(fn ($l) => [$l->ledger_id, (string) $l->debit, (string) $l->credit])->all())->toBe([
            [$this->bank->id, '0.00', '6200.50'], [$this->supplier->id, '5000.00', '0.00'], [$this->rent->id, '1200.50', '0.00'],
        ])
        ->and(($this->entries)()->count())->toBe(0);   // a draft is not in the books

    $posted = ($this->approve)($v);

    expect($posted->isPosted())->toBeTrue()->and(($this->entries)()->count())->toBe(3)
        ->and((string) ($this->entries)()->sum('debit'))->toBe((string) ($this->entries)()->sum('credit'))
        ->and(($this->entries)()->where('ledger_id', $this->bank->id)->value('credit'))->toBe('6200.50');

    // asked again (a replayed event, the retry command, the button): nothing more
    expect(inCompany($this->acme, fn () => app(VoucherPoster::class)->post($posted)))->toBeFalse()->and(($this->entries)()->count())->toBe(3);
    Artisan::call('accounts:post-vouchers');
    expect(($this->entries)()->count())->toBe(3);
});

it('refuses what does not balance or does not belong: an unequal journal, cash on a journal, a contra to a non-cash account, a future date, a date before the books', function () {
    $journal = fn (array $lines, array $more = []) => ($this->preview)(['voucher_type' => 'journal', 'lines' => $lines] + $more);

    expect($journal([['ledger_id' => (string) $this->rent->id, 'debit' => '100'], ['ledger_id' => (string) $this->supplier->id, 'credit' => '90']]))->toHaveKey('lines')
        ->and($journal([['ledger_id' => (string) $this->rent->id, 'debit' => '100'], ['ledger_id' => (string) $this->bank->id, 'credit' => '100']]))->toHaveKey('lines.1.ledger_id')
        ->and($journal([['ledger_id' => (string) $this->rent->id, 'debit' => '100', 'credit' => '100'], ['ledger_id' => (string) $this->supplier->id, 'credit' => '100']]))->toHaveKey('lines.0.debit')
        ->and($journal([['ledger_id' => (string) $this->rent->id, 'debit' => '-5'], ['ledger_id' => (string) $this->supplier->id, 'credit' => '5']]))->toHaveKey('lines.0.debit')
        ->and($journal([['ledger_id' => (string) $this->rent->id, 'debit' => '100'], ['ledger_id' => (string) $this->supplier->id, 'credit' => '100']]))->toBe([]);

    $contra = ($this->preview)(['voucher_type' => 'contra', 'head_ledger_id' => (string) $this->cash->id, 'lines' => [['ledger_id' => (string) $this->rent->id, 'amount' => '10']]]);
    $toSelf = ($this->preview)(['voucher_type' => 'contra', 'head_ledger_id' => (string) $this->cash->id, 'lines' => [['ledger_id' => (string) $this->cash->id, 'amount' => '10']]]);
    $paysBank = ($this->preview)(['voucher_type' => 'payment', 'head_ledger_id' => (string) $this->cash->id, 'lines' => [['ledger_id' => (string) $this->bank->id, 'amount' => '10']]]);
    $noHead = ($this->preview)(['voucher_type' => 'payment', 'head_ledger_id' => (string) $this->rent->id, 'lines' => [['ledger_id' => (string) $this->supplier->id, 'amount' => '10']]]);

    expect($contra)->toHaveKey('lines.0.ledger_id')->and($toSelf)->toHaveKey('lines.0.ledger_id')->and($paysBank['lines.0.ledger_id'])->toContain('contra')->and($noHead)->toHaveKey('head_ledger_id');

    $dated = fn (string $date) => ($this->preview)(['voucher_type' => 'journal', 'voucher_date' => $date, 'lines' => [['ledger_id' => (string) $this->rent->id, 'debit' => '1'], ['ledger_id' => (string) $this->supplier->id, 'credit' => '1']]]);

    expect($dated(now()->addDay()->toDateString())['voucher_date'])->toContain('future')
        ->and($dated(Carbon::parse($this->start)->subDay()->toDateString())['voucher_date'])->toContain('books begin');
});

it('keeps the maker away from approving their own voucher, and locks a voucher once it is sent', function () {
    $admin = makeUser(['Company Admin'], [$this->acme]);
    $v = ($this->make)(['voucher_type' => 'receipt', 'head_ledger_id' => (string) $this->bank->id, 'lines' => [['ledger_id' => (string) $this->customer->id, 'amount' => '25000']]], $admin);

    expect($v->lines()->first()->debit)->toBe('25000.00');   // a receipt debits the bank

    inCompany($this->acme, fn () => app(ApprovalService::class)->submit($v, $admin));

    expect(fn () => inCompany($this->acme, fn () => app(ApprovalService::class)->approve($v->fresh(), $admin)))->toThrow(AuthorizationException::class)
        ->and(fn () => $v->fresh()->forceFill(['narration' => 'changed'])->save())->toThrow(LogicException::class)
        ->and(fn () => $v->fresh()->delete())->toThrow(LogicException::class);
});

it('puts a posted voucher right only by a reversal, approved like any other, one at a time', function () {
    $v = ($this->approve)(($this->payment)());

    $reversal = ($this->as)($this->accounts, fn () => app(VoucherService::class)->reverse($v, now()->toDateString(), 'Paid to the wrong supplier', $this->accounts));

    expect($reversal->isReversal())->toBeTrue()->and($reversal->voucher_number)->toStartWith('PV/AHD/')->and($reversal->isPosted())->toBeFalse()
        ->and($reversal->lines()->get()->map(fn ($l) => [$l->ledger_id, (string) $l->debit, (string) $l->credit])->all())->toBe([
            [$this->bank->id, '6200.50', '0.00'], [$this->supplier->id, '0.00', '5000.00'], [$this->rent->id, '0.00', '1200.50'],
        ])
        ->and(fn () => ($this->as)($this->accounts, fn () => app(VoucherService::class)->reverse($v->fresh(), now()->toDateString(), 'Second try', $this->accounts)))->toThrow(FieldRuleException::class, 'already waiting')
        ->and(fn () => ($this->as)($this->accounts, fn () => app(VoucherService::class)->update($reversal, [], $this->accounts)))->toThrow(FieldRuleException::class);

    ($this->approve)($reversal);

    $net = fn ($ledger) => (string) ($this->entries)()->where('ledger_id', $ledger->id)->selectRaw('SUM(debit - credit) as n')->value('n');

    expect($v->fresh()->reversed_at)->not->toBeNull()->and($v->fresh()->reversed_by_voucher_id)->toBe($reversal->id)
        ->and($net($this->bank))->toBe('0.00')->and($net($this->supplier))->toBe('0.00')->and($net($this->rent))->toBe('0.00')
        ->and(fn () => ($this->as)($this->accounts, fn () => app(VoucherService::class)->reverse($v->fresh(), now()->toDateString(), 'Again please', $this->accounts)))->toThrow(FieldRuleException::class, 'already been reversed');
});

it('keeps a cancelled draft with its number, and never posts it', function () {
    $v = ($this->payment)();
    $cancelled = ($this->as)($this->accounts, fn () => app(VoucherService::class)->cancel($v, 'Entered twice', $this->accounts));

    expect($cancelled->isCancelled())->toBeTrue()->and($cancelled->voucher_number)->toBe($v->voucher_number)
        ->and(fn () => inCompany($this->acme, fn () => app(ApprovalService::class)->submit($cancelled, $this->accounts)))->toThrow(ApprovalStateException::class, 'cancelled');
});

it('stops posting into locked books, keeps the reason on the voucher and posts it once the lock is lifted', function () {
    $twoDaysAgo = now()->subDays(2)->toDateString();
    $v = ($this->payment)(['voucher_date' => max($twoDaysAgo, $this->start)]);
    inCompany($this->acme, fn () => app(ApprovalService::class)->submit($v, $this->accounts));

    $locks = app(BookLocks::class);
    inCompany($this->acme, fn () => $locks->set($this->acme->id, null, now()->subDay()->toDateString(), 'September return filed', $this->finance));

    // the approval stands; the posting waits, with the reason
    inCompany($this->acme, fn () => app(ApprovalService::class)->approve($v->fresh(), $this->finance));

    expect($v->fresh()->isApproved())->toBeTrue()->and($v->fresh()->isPosted())->toBeFalse()->and($v->fresh()->post_error)->toContain('locked')
        ->and(($this->entries)()->count())->toBe(0)
        ->and(($this->preview)(['voucher_type' => 'journal', 'voucher_date' => max($twoDaysAgo, $this->start), 'lines' => []])['voucher_date'])->toContain('locked');

    inCompany($this->acme, fn () => $locks->set($this->acme->id, null, null, 'Re-opened to post the approved payment', $this->finance));
    Artisan::call('accounts:post-vouchers');

    expect($v->fresh()->isPosted())->toBeTrue()->and(($this->entries)()->count())->toBe(3);
});

it('takes no new entries on a frozen account, and lets them through once it is thawed', function () {
    $freezes = app(LedgerFreezes::class);
    inCompany($this->acme, fn () => $freezes->set($this->supplier, true, 'Under dispute', $this->finance));

    expect(($this->preview)(['voucher_type' => 'payment', 'head_ledger_id' => (string) $this->bank->id, 'lines' => [['ledger_id' => (string) $this->supplier->id, 'amount' => '10']]])['lines'])->toContain('frozen')
        ->and(fn () => inCompany($this->acme, fn () => $freezes->set($this->supplier, true, 'Again', $this->finance)))->toThrow(ValidationException::class);

    inCompany($this->acme, fn () => $freezes->set($this->supplier, false, 'Dispute settled', $this->finance));

    expect(($this->preview)(['voucher_type' => 'payment', 'head_ledger_id' => (string) $this->bank->id, 'lines' => [['ledger_id' => (string) $this->supplier->id, 'amount' => '10']]]))->toBe([]);
});

it('works out the trial balance, a ledger statement and the day book from the posted entries only', function () {
    // opening balances: dated the day the books begin, whatever was typed
    $opening = ($this->make)(['voucher_type' => 'opening', 'voucher_date' => now()->toDateString(), 'lines' => [
        ['ledger_id' => (string) $this->bank->id, 'debit' => '100000'], ['ledger_id' => (string) $this->customer->id, 'debit' => '20000'], ['ledger_id' => (string) $this->capital->id, 'credit' => '120000'],
    ]]);
    expect($opening->voucher_date->toDateString())->toBe($this->start)->and($opening->voucher_number)->toStartWith('OB/');
    ($this->approve)($opening);
    ($this->approve)(($this->payment)());
    ($this->payment)();   // a draft: not in the books

    [$tb, $totals, $statement, $day] = ($this->as)($this->finance, function () {
        $books = app(BookFigures::class);
        $tb = $books->trialBalance(now()->toDateString(), now()->toDateString());

        return [$tb->keyBy('ledger'), $books->totals($tb), $books->statement($this->bank->id, now()->toDateString(), null), $books->dayBook(null, null)->get()];
    });

    expect($tb['HDFC Current'])->toMatchArray(['opening_debit' => '100000.00', 'credit' => '6200.50', 'closing_debit' => '93799.50', 'closing_credit' => '0.00'])
        ->and($tb['Share Capital'])->toMatchArray(['opening_credit' => '120000.00', 'closing_credit' => '120000.00'])
        ->and($tb['Ahmedabad Steel'])->toMatchArray(['debit' => '5000.00', 'closing_debit' => '5000.00'])
        ->and($totals['balanced'])->toBeTrue()->and($totals['closing_debit'])->toBe('120000.00')->and($totals['closing_debit'])->toBe($totals['closing_credit'])
        ->and($statement['opening'])->toBe('100000.00')->and($statement['closing'])->toBe('93799.50')->and($statement['rows'][0]['particulars'])->toBe('Ahmedabad Steel, Office Rent')
        ->and(BookFigures::sided($statement['closing']))->toBe('93,799.50 Dr')
        ->and($day)->toHaveCount(6);   // three opening lines and three payment lines; the draft is not there
});

it('shows a person the vouchers and books of their own branches only', function () {
    ($this->approve)(($this->payment)());   // at Ahmedabad
    ($this->approve)(($this->make)(['voucher_type' => 'payment', 'location_id' => (string) $this->srt->id, 'head_ledger_id' => (string) $this->cash->id, 'lines' => [['ledger_id' => (string) $this->rent->id, 'amount' => '700']]]));

    $seen = ($this->as)($this->ahdAccounts, fn () => [Voucher::query()->pluck('location_id')->unique()->values()->all(), app(BookFigures::class)->trialBalance(null, null)->pluck('ledger')->all()]);

    expect($seen[0])->toBe([$this->ahd->id])->and($seen[1])->not->toContain('Cash in Hand')
        ->and(($this->preview)(['voucher_type' => 'payment', 'location_id' => (string) $this->srt->id, 'head_ledger_id' => (string) $this->bank->id, 'lines' => [['ledger_id' => (string) $this->rent->id, 'amount' => '1']]], $this->ahdAccounts))->toHaveKey('location_id');
});

it('runs the three books reports, and keeps them from people without the right to the books', function () {
    ($this->approve)(($this->payment)());
    $catalog = app(ReportCatalog::class);
    $run = fn (string $key, array $filters, User $user) => ($this->as)($user, function () use ($catalog, $key, $filters, $user) {
        $report = $catalog->find($key);
        $input = ReportInput::resolve($report, $filters, $user);

        return ['rows' => iterator_to_array($report->rows($input, $user), false), 'summary' => $report->summary($input, $user), 'may' => $report->canRun($user)];
    });

    $tb = $run('trial-balance', [], $this->finance);
    $ledger = $run('ledger-statement', ['choice' => (string) $this->bank->id], $this->finance);
    $day = $run('day-book', ['from' => now()->toDateString(), 'to' => now()->toDateString(), 'choice' => 'payment'], $this->finance);

    expect($tb['summary']['Balanced'])->toBe('Yes')->and($tb['rows'])->toHaveCount(3)
        ->and(array_column($ledger['rows'], 'particulars'))->toBe(['Opening balance', 'Ahmedabad Steel, Office Rent', 'Closing balance'])
        ->and($ledger['summary']['Closing'])->toBe('6,200.50 Cr')
        ->and($day['rows'])->toHaveCount(3)->and($day['summary']['Debits'])->toBe('₹ 6,200.50')
        ->and($run('trial-balance', [], $this->bde)['may'])->toBeFalse();
});

it('lets the screens enter, show and list vouchers, and refuses them to people without the right', function () {
    $component = Livewire::actingAs($this->accounts)->test(VoucherForm::class, ['type' => 'payment'])
        ->set('locationId', (string) $this->ahd->id)->set('headLedgerId', (string) $this->bank->id)
        ->call('pickLedger', 0, $this->rent->id)->set('rows.0.amount', '4500')->call('save')->assertHasNoErrors();

    $v = Voucher::withoutGlobalScopes(Tenancy::SCOPES)->where('company_id', $this->acme->id)->sole();
    $component->assertRedirect(route('accounts.vouchers.show', $v));

    Livewire::actingAs($this->accounts)->test(VoucherShow::class, ['voucher' => $v])->assertSee($v->voucher_number)->assertSee('Office Rent')->assertSee('4,500.00');
    Livewire::actingAs($this->accounts)->test(VoucherList::class)->assertSeeHtml('wire:key="vc-'.$v->id.'"');
    Livewire::actingAs($this->finance)->test(BookControls::class)->assertSee('books begin');

    $this->actingAs($this->bde)->get(route('accounts.vouchers.index'))->assertForbidden();
    $this->actingAs($this->bde)->get(route('accounts.vouchers.show', $v))->assertForbidden();
    $this->actingAs($this->accounts)->get(route('accounts.vouchers.create', 'payment'))->assertOk();
    $this->actingAs($this->finance)->get(route('accounts.vouchers.create', 'payment'))->assertForbidden();   // the checker does not make vouchers
});

it('opens the first financial year once and each next one in turn', function () {
    $years = app(FinancialYears::class);
    $other = makeCompany('BETA');

    expect(fn () => $years->open($other->id, $this->accounts, '2001-04-01'))->toThrow(FieldRuleException::class)
        ->and($years->next($this->acme->id)['starts_on'])->toBe(Carbon::parse($this->start)->addYear()->toDateString())
        ->and($years->all($this->acme->id))->toHaveCount(1)
        ->and(fn () => $years->all($this->acme->id)->first()->forceFill(['label' => 'x'])->save())->toThrow(LogicException::class);
});

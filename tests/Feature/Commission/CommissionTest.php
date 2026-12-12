<?php

use App\Modules\Commission\Http\Livewire\CommissionPlanShow;
use App\Modules\Commission\Http\Livewire\CommissionRunShow;
use App\Modules\Commission\Http\Livewire\MyCommission;
use App\Modules\Commission\Models\CommissionPlanVersion;
use App\Modules\Commission\Models\CommissionRule;
use App\Modules\Commission\Models\CommissionRunLine;
use App\Modules\Commission\Services\CommissionCalculator;
use App\Modules\Commission\Services\CommissionPlanService;
use App\Modules\Commission\Services\CommissionRunService;
use App\Modules\CRM\Exceptions\FieldRuleException;
use App\Modules\Reports\Services\ReportCatalog;
use App\Modules\Reports\Support\ReportInput;
use App\Modules\Sales\Models\SalesInvoiceItem;
use App\Modules\Sales\Services\SalesOrderService;
use App\Modules\Sales\Services\SalesReturnService;
use App\Modules\Shared\Models\Scopes\Tenancy;
use App\Modules\Shared\Services\ApprovalService;
use App\Modules\Shared\Tenancy\TenantContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;

/*
 * C1: commission. October 2026. Bhavin (on the field team) sells 10 bolts at ₹125.50 (₹1,255) and 2.5 kg of wire at ₹80 (₹200), and the customer returns 4 bolts (₹502); Bina sells 20 bolts
 * (₹2,510). Bolts are in the group Bolts, under Fasteners; wire is in Wires. The scheme pays 1 % on everything, 2 % on Fasteners (so on Bolts too), 1.5 % to the field team on Wires, and
 * 3 % to Bina on anything. So Bhavin: 25.10 + 3.00 − 10.04 = 18.06 on ₹953; Bina: 75.30 on ₹2,510 — ₹93.36 on ₹3,463. Tax (GST) is never counted.
 */

beforeEach(function () {
    Carbon::setTestNow('2026-10-12 10:00:00');
    Notification::fake();

    $this->acme = makeCompany('ACME', ['state_code' => '24', 'gstin' => gstinFor('24', 'ABCDE1234F')]);
    seedDefaults($this->acme);
    $this->ahd = makeLocation($this->acme, 'AHD', ['state_code' => '24']);

    $this->accounts = makeUser(['Accounts User'], [$this->acme]);
    $this->finance = makeUser(['Finance Controller'], [$this->acme]);
    $this->manager = makeUser(['Sales Manager'], [$this->acme]);
    $this->bhavin = makeUser(['BDE / Field Salesperson'], [$this->acme], [$this->ahd]);
    $this->bina = makeUser(['BDE / Field Salesperson'], [$this->acme], [$this->ahd]);
    $this->approver = makeUser(['Approver'], [$this->acme]);
    $this->team = makeTeam($this->acme, $this->manager, [$this->bhavin, $this->bina]);

    $fasteners = itemGroupId($this->acme, 'FAST', 'Fasteners');
    $this->bolts = itemGroupId($this->acme, 'BOLT', 'Bolts');
    DB::table('item_groups')->where('id', $this->bolts)->update(['parent_id' => $fasteners]);
    $this->fasteners = $fasteners;
    $this->wires = itemGroupId($this->acme, 'WIRE', 'Wires');

    $this->bolt = makeUsableItem($this->acme, 'MS Hex Bolt M10', ['item_group_id' => (string) $this->bolts]);
    $this->wire = makeUsableItem($this->acme, 'Steel Wire 2mm', ['base_unit_id' => (string) unitId($this->acme, 'KG'), 'gst_rate' => '12', 'item_group_id' => (string) $this->wires]);
    makeStandardRate($this->acme, $this->bolt, $this->ahd, '125.50');
    makeStandardRate($this->acme, $this->wire, $this->ahd, '80');
    $customer = makeCustomer($this->acme, 'Shree Ganesh Industries', ['credit_limit' => '5000000', 'credit_days' => '30']);

    $sell = function ($who, array $lines) use ($customer) {
        $deal = approveDocument($this->acme, makeDeal($this->acme, $who, makeLead($this->acme, $who, $this->ahd, [], $lines), ['customer_ledger_id' => (string) $customer->id]), $who, $this->approver);

        return makeSalesOrder($this->acme, $who, $deal, $customer, [], null, 'approved', $this->approver);
    };
    $this->bhavinOrder = $sell($this->bhavin, [lineRow($this->bolt, '10', ''), lineRow($this->wire, '2.5', '')]);
    $this->binaOrder = $sell($this->bina, [lineRow($this->bolt, '20', '')]);

    $line = SalesInvoiceItem::query()->where('sales_invoice_id', $this->bhavinOrder->invoice->id)->where('item_name', 'MS Hex Bolt M10')->firstOrFail();
    $return = inCompany($this->acme, fn () => app(SalesReturnService::class)->create($this->bhavinOrder->invoice->fresh(), ['return_type' => 'return', 'reason' => 'Damaged in transit', 'lines' => [$line->id => '4']], $this->accounts));
    approveDocument($this->acme, $return, $this->accounts, $this->approver);

    $this->do = fn (callable $call) => inCompany($this->acme, $call);
    $this->as = function ($user) {
        $this->actingAs($user);
        app(TenantContext::class)->flush();

        return $user;
    };
    $this->plans = fn (callable $call, $by = null) => ($this->do)(function () use ($call, $by) {
        ($this->as)($by ?? $this->accounts);

        return $call(app(CommissionPlanService::class), $by ?? $this->accounts);
    });
    $this->runs = fn (callable $call, $by = null) => ($this->do)(function () use ($call, $by) {
        ($this->as)($by ?? $this->accounts);

        return $call(app(CommissionRunService::class), $by ?? $this->accounts);
    });
    $this->rules = fn () => [
        ['user_id' => '', 'sales_team_id' => '', 'item_group_id' => '', 'rate_percent' => '1'],
        ['user_id' => '', 'sales_team_id' => '', 'item_group_id' => (string) $this->fasteners, 'rate_percent' => '2'],
        ['user_id' => '', 'sales_team_id' => (string) $this->team->id, 'item_group_id' => (string) $this->wires, 'rate_percent' => '1.5'],
        ['user_id' => (string) $this->bina->id, 'sales_team_id' => '', 'item_group_id' => '', 'rate_percent' => '3'],
    ];
    $this->scheme = function () {
        $plan = ($this->plans)(fn ($s, $u) => $s->create(['code' => 'SALES', 'name' => 'Sales commission'], $u));
        $draft = CommissionPlanVersion::query()->where('commission_plan_id', $plan->id)->sole();
        ($this->plans)(fn ($s, $u) => $s->save($draft, ['effective_from' => '2026-10-01', 'effective_to' => '', 'returns' => 'deduct', 'rules' => ($this->rules)()], $u));
        ($this->plans)(fn ($s, $u) => $s->publish($draft->fresh(), $u));

        return $plan->fresh();
    };
});

afterEach(fn () => Carbon::setTestNow());

it('pays each line by the most specific rule, on the taxable value, and takes returns back', function () {
    $plan = ($this->scheme)();
    Carbon::setTestNow('2026-11-03 09:00:00');

    $run = ($this->runs)(fn ($s, $u) => $s->calculate($plan, '2026-10-01', '2026-10-31', $u));
    $lines = CommissionRunLine::withoutGlobalScopes(Tenancy::SCOPES)->where('commission_run_id', $run->id)->orderBy('id')->get();
    $of = fn ($who, string $item, string $source = 'invoice') => $lines->first(fn ($l) => $l->user_id === $who->id && $l->item_name === $item && $l->source === $source);

    expect($run->run_number)->toBe('SALES/2026-10/v1')->and((string) $run->base_amount)->toBe('3463.00')->and((string) $run->commission_amount)->toBe('93.36')
        ->and((string) $run->payable_amount)->toBe('93.36')
        ->and([(string) $of($this->bhavin, 'MS Hex Bolt M10')->rate_percent, (string) $of($this->bhavin, 'MS Hex Bolt M10')->commission])->toBe(['2.0000', '25.10'])     // Fasteners, the bolts’ parent
        ->and([(string) $of($this->bhavin, 'Steel Wire 2mm')->rate_percent, (string) $of($this->bhavin, 'Steel Wire 2mm')->commission])->toBe(['1.5000', '3.00'])       // the team on Wires
        ->and([(string) $of($this->bhavin, 'MS Hex Bolt M10', 'return')->base, (string) $of($this->bhavin, 'MS Hex Bolt M10', 'return')->commission])->toBe(['-502.00', '-10.04'])
        ->and([(string) $of($this->bina, 'MS Hex Bolt M10')->rate_percent, (string) $of($this->bina, 'MS Hex Bolt M10')->commission])->toBe(['3.0000', '75.30']);       // the person beats the group

    $people = collect(($this->runs)(fn ($s) => $s->people($run)))->keyBy('user_id');
    expect($people[$this->bhavin->id])->toMatchArray(['base' => '953.00', 'commission' => '18.06', 'payable' => '18.06'])
        ->and($people[$this->bina->id])->toMatchArray(['base' => '2510.00', 'commission' => '75.30']);

    // a version that ignores returns would not take the 10.04 back; half away from zero to the paisa
    expect(CommissionCalculator::commission('-502.00', '2.0000'))->toBe('-10.04')->and(CommissionCalculator::commission('0.25', '2.0000'))->toBe('0.01');
});

it('keeps published rates as they were, and refuses a second version over the same days', function () {
    $plan = ($this->scheme)();
    $v1 = CommissionPlanVersion::query()->where('commission_plan_id', $plan->id)->sole();

    expect(fn () => $v1->forceFill(['returns' => 'ignore'])->save())->toThrow(LogicException::class)
        ->and(fn () => CommissionRule::query()->where('commission_plan_version_id', $v1->id)->first()->forceFill(['rate_percent' => '9'])->save())->toThrow(LogicException::class)
        ->and(fn () => ($this->plans)(fn ($s, $u) => $s->save($v1, ['effective_from' => '2026-10-01', 'rules' => []], $u)))->toThrow(FieldRuleException::class);

    // the next version starts as a copy; it may not cover days v1 still covers (v1 is open-ended)
    $v2 = ($this->plans)(fn ($s, $u) => $s->draft($plan, $u));
    expect($v2->version)->toBe(2)->and(CommissionRule::query()->where('commission_plan_version_id', $v2->id)->count())->toBe(4);
    ($this->plans)(fn ($s, $u) => $s->save($v2, ['effective_from' => '2026-12-01', 'returns' => 'ignore', 'rules' => [['user_id' => '', 'sales_team_id' => '', 'item_group_id' => '', 'rate_percent' => '1.25']]], $u));
    expect(fn () => ($this->plans)(fn ($s, $u) => $s->publish($v2->fresh(), $u)))->toThrow(FieldRuleException::class, 'already covers');

    // bad rates are said where they are
    try {
        ($this->plans)(fn ($s, $u) => $s->save($v2->fresh(), ['effective_from' => '2026-12-01', 'rules' => [['rate_percent' => '101'], ['user_id' => '999999', 'rate_percent' => '1']]], $u));
        $this->fail('bad rates were saved');
    } catch (ValidationException $e) {
        expect(array_keys($e->errors()))->toBe(['rules.0.rate_percent', 'rules.1.user_id']);
    }

    // a salesperson may read the scheme, not change it
    expect(fn () => ($this->plans)(fn ($s, $u) => $s->draft($plan, $u), $this->bhavin))->toThrow(HttpException::class);
});

it('versions the runs of a period: a draft is replaced, a waiting one blocks, an approved one is adjusted by the difference', function () {
    $plan = ($this->scheme)();
    Carbon::setTestNow('2026-11-03 09:00:00');

    expect(fn () => ($this->runs)(fn ($s, $u) => $s->calculate($plan, '2026-11-01', '2026-11-30', $u)))->toThrow(ValidationException::class);   // not over yet

    $v1 = ($this->runs)(fn ($s, $u) => $s->calculate($plan, '2026-10-01', '2026-10-31', $u));
    $v2 = ($this->runs)(fn ($s, $u) => $s->calculate($plan, '2026-10-01', '2026-10-31', $u));
    expect($v1->fresh()->state)->toBe('superseded')->and($v2->run_version)->toBe(2);

    ($this->runs)(fn ($s, $u) => $s->submit($v2, $u));
    expect(fn () => ($this->runs)(fn ($s, $u) => $s->calculate($plan, '2026-10-01', '2026-10-31', $u)))->toThrow(FieldRuleException::class, 'waiting for approval');

    // the person who calculated it may not approve it; Finance does
    expect(fn () => ($this->do)(fn () => app(ApprovalService::class)->approve($v2->fresh(), $this->accounts)))->toThrow('You are not an approver for this level.');   // Accounts calculate, they do not approve
    ($this->do)(fn () => app(ApprovalService::class)->approve($v2->fresh(), $this->finance));
    expect($v2->fresh()->isApproved())->toBeTrue()
        ->and(fn () => $v2->fresh()->forceFill(['state' => 'superseded'])->save())->toThrow(LogicException::class);

    // Bina's October order is cancelled in November: October is calculated again and the new run takes her 75.30 back
    ($this->do)(fn () => app(SalesOrderService::class)->cancel($this->binaOrder->fresh(), 'Customer withdrew', $this->manager));
    $v3 = ($this->runs)(fn ($s, $u) => $s->calculate($plan, '2026-10-01', '2026-10-31', $u));
    $people = collect(($this->runs)(fn ($s) => $s->people($v3)))->keyBy('user_id');

    expect($v3->run_version)->toBe(3)->and((string) $v3->commission_amount)->toBe('18.06')->and((string) $v3->already_approved)->toBe('93.36')->and((string) $v3->payable_amount)->toBe('-75.30')
        ->and($people[$this->bina->id])->toMatchArray(['commission' => '0.00', 'before' => '75.30', 'payable' => '-75.30'])
        ->and($people[$this->bhavin->id])->toMatchArray(['commission' => '18.06', 'before' => '18.06', 'payable' => '0.00'])
        ->and($v2->fresh()->state)->toBe('current');                                                     // an approved run is never superseded
});

it('shows a salesperson only their own commission, and the runs only to those who see everyone’s', function () {
    $plan = ($this->scheme)();
    Carbon::setTestNow('2026-11-03 09:00:00');
    $run = ($this->runs)(fn ($s, $u) => $s->calculate($plan, '2026-10-01', '2026-10-31', $u));
    ($this->runs)(fn ($s, $u) => $s->submit($run, $u));
    ($this->do)(fn () => app(ApprovalService::class)->approve($run->fresh(), $this->finance));

    Livewire::actingAs($this->bhavin)->test(MyCommission::class)->assertOk()->assertSee('18.06')->assertDontSee('75.30')
        ->call('toggleRun', $run->id)->assertSee('Steel Wire 2mm');
    Livewire::actingAs($this->bina)->test(MyCommission::class)->assertSee('75.30')->assertDontSee('18.06');

    $this->actingAs($this->bhavin)->get(route('commission.runs.show', $run->id))->assertForbidden();
    $this->actingAs($this->manager)->get(route('commission.runs.index'))->assertForbidden();                 // a manager sees their own, not the team's payouts
    Livewire::actingAs($this->accounts)->test(CommissionRunShow::class, ['run' => $run->fresh()])->assertOk()->assertSee('93.36')->assertSee($this->bina->name);

    // the report: everyone for Accounts, only oneself for a salesperson
    $rows = fn ($u) => ($this->do)(function () use ($u) {
        ($this->as)($u);
        $report = app(ReportCatalog::class)->find('commission-payable');

        return collect(iterator_to_array($report->rows(ReportInput::resolve($report, ['from' => '2026-11-01', 'to' => '2026-11-30'], $u), $u), false));
    });
    expect($rows($this->accounts)->pluck('person')->sort()->values()->all())->toBe(collect([$this->bhavin->name, $this->bina->name])->sort()->values()->all())
        ->and($rows($this->bhavin)->pluck('person')->all())->toBe([$this->bhavin->name])
        ->and($rows($this->bhavin)->first()['payable'])->toBe('18.06');
});

it('edits and publishes a draft from the scheme’s page', function () {
    $plan = ($this->plans)(fn ($s, $u) => $s->create(['code' => 'SPIFF', 'name' => 'Festive push'], $u));

    Livewire::actingAs($this->accounts)->test(CommissionPlanShow::class, ['plan' => $plan])->assertOk()
        ->set('header.effective_from', '2026-10-01')->set('rules.0.rate_percent', '4')->set('rules.0.item_group_id', (string) $this->wires)
        ->call('publishDraft')->assertHasNoErrors()->assertSee('is published');

    expect(CommissionPlanVersion::query()->where('commission_plan_id', $plan->id)->sole()->state)->toBe('published');
    Livewire::actingAs($this->bhavin)->test(CommissionPlanShow::class, ['plan' => $plan])->assertOk()->assertSee('4 %')->assertDontSee('New version (from the latest)')->assertDontSee('Save the draft');
});

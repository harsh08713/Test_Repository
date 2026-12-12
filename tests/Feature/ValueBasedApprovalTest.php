<?php

use App\Modules\Procurement\Models\PurchaseOrder;
use App\Modules\Procurement\Services\PurchaseOrderService;
use App\Modules\Shared\Enums\ApprovalLevelStatus;
use App\Modules\Shared\Enums\ApprovalStatus;
use App\Modules\Shared\Http\Livewire\Settings\ApprovalLevels;
use App\Modules\Shared\Models\Approval;
use App\Modules\Shared\Models\ApprovalLevel;
use App\Modules\Shared\Services\ApprovalService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

/*
 * Value-based approval: a level with an "amount from" applies only to a document worth at least that much. Purchase orders: level 1 is Accounts, level 2 is the Finance Controller and
 * applies from ₹1,00,000. A purchase order of 1,000 Nos at ₹50 is ₹50,000 (Accounts alone); 4,000 at ₹50 is ₹2,00,000 (both); 2,000 at ₹50 is exactly ₹1,00,000 (both: "from" includes the amount).
 */

beforeEach(function () {
    Carbon::setTestNow('2026-10-12 09:30:00');
    Notification::fake();

    $this->acme = makeCompany('ACME');
    seedDefaults($this->acme);
    $this->ahd = makeLocation($this->acme, 'AHD');

    $this->purchase = makeUser(['Purchase User'], [$this->acme]);
    $this->accounts = makeUser(['Accounts User'], [$this->acme]);
    $this->finance = makeUser(['Finance Controller'], [$this->acme]);
    $this->admin = makeUser(['Company Admin'], [$this->acme]);
    $this->bde = makeUser(['BDE / Field Salesperson'], [$this->acme]);

    $this->supplier = makeLedger($this->acme, $this->purchase, 'supplier', ['ledger' => ['name' => 'Steel Traders']], true, $this->accounts);
    $this->bolt = makeItem($this->acme, $this->purchase, ['item' => ['name' => 'MS Hex Bolt M10']], 'approved');

    $this->do = fn (callable $call) => inCompany($this->acme, $call);
    $this->chain = function (array $levels, string $type = 'purchase_order') {
        foreach ($levels as $i => $level) {
            $row = new ApprovalLevel(['document_type' => $type, 'level' => $i + 1, ...$level]);
            $row->forceFill(['company_id' => $this->acme->id])->save();
        }
    };
    $this->standardChain = fn () => ($this->chain)([
        ['name' => 'Accounts review', 'approver_role' => 'Accounts User'],
        ['name' => 'Finance Controller', 'approver_role' => 'Finance Controller', 'amount_from' => '100000'],
    ]);
    $this->po = fn (string $qty) => ($this->do)(fn () => app(PurchaseOrderService::class)->create([
        'location_id' => (string) $this->ahd->id, 'supplier_ledger_id' => (string) $this->supplier->id,
        'items' => [['item_id' => (string) $this->bolt->id, 'unit_id' => (string) $this->bolt->base_unit_id, 'quantity' => $qty, 'rate' => '50']],
    ], $this->purchase));
    $this->submit = fn (PurchaseOrder $po) => ($this->do)(fn () => app(ApprovalService::class)->submit($po->fresh(), $this->purchase));
    $this->approve = fn (PurchaseOrder $po, $by) => ($this->do)(fn () => app(ApprovalService::class)->approve($po->fresh(), $by));
    $this->levelsOf = fn (PurchaseOrder $po) => Approval::withoutGlobalScopes()->where('approvable_type', $po->getMorphClass())->where('approvable_id', $po->id)->orderBy('level')->get();
});

afterEach(fn () => Carbon::setTestNow());

it('asks only Accounts to approve a purchase order below the threshold', function () {
    ($this->standardChain)();
    $po = ($this->po)('1000');   // ₹50,000

    ($this->submit)($po);
    $levels = ($this->levelsOf)($po);

    expect((string) $po->fresh()->total_amount)->toBe('50000.00')->and($levels)->toHaveCount(1)->and($levels[0]->level_name)->toBe('Accounts review');

    ($this->approve)($po, $this->accounts);
    expect($po->fresh()->approval_status)->toBe(ApprovalStatus::Approved);
});

it('adds the Finance Controller’s level from the threshold up, and needs both', function () {
    ($this->standardChain)();

    foreach (['4000', '2000'] as $qty) {   // ₹2,00,000 and exactly ₹1,00,000
        $po = ($this->po)($qty);
        ($this->submit)($po);
        $levels = ($this->levelsOf)($po);

        expect($levels->pluck('level')->all())->toBe([1, 2])->and($levels->pluck('level_name')->all())->toBe(['Accounts review', 'Finance Controller']);

        ($this->approve)($po, $this->accounts);
        expect($po->fresh()->approval_status)->toBe(ApprovalStatus::Pending)->and(($this->levelsOf)($po)[1]->status)->toBe(ApprovalLevelStatus::Pending);

        ($this->approve)($po, $this->finance);
        expect($po->fresh()->approval_status)->toBe(ApprovalStatus::Approved);
    }
});

it('works the chain out again when the order is changed and sent again', function () {
    ($this->standardChain)();
    $po = ($this->po)('4000');   // ₹2,00,000: two levels
    ($this->submit)($po);
    expect(($this->levelsOf)($po))->toHaveCount(2);

    // rejected, made smaller (₹50,000) and sent again: one level now
    ($this->do)(fn () => app(ApprovalService::class)->reject($po->fresh(), $this->accounts, 'Too many'));
    ($this->do)(fn () => app(PurchaseOrderService::class)->update($po->fresh(), [
        'location_id' => (string) $this->ahd->id, 'supplier_ledger_id' => (string) $this->supplier->id,
        'items' => [['item_id' => (string) $this->bolt->id, 'unit_id' => (string) $this->bolt->base_unit_id, 'quantity' => '1000', 'rate' => '50']],
    ], $this->purchase));
    ($this->submit)($po);

    $second = ($this->levelsOf)($po)->where('cycle', 2);
    expect($second)->toHaveCount(1)->and($second->first()->level)->toBe(1);
});

it('falls back to the single default approval when no level applies, never to no approval', function () {
    ($this->chain)([['name' => 'Finance Controller', 'approver_role' => 'Finance Controller', 'amount_from' => '100000']]);
    $po = ($this->po)('1000');   // ₹50,000: below the only level

    ($this->submit)($po);
    $levels = ($this->levelsOf)($po);

    expect($levels)->toHaveCount(1)->and($levels[0]->approver_role)->toBeNull();   // anyone holding purchase_order.approve

    ($this->approve)($po, $this->accounts);
    expect($po->fresh()->approval_status)->toBe(ApprovalStatus::Approved);
});

it('leaves a threshold level out for a document that has no value', function () {
    ($this->chain)([['name' => 'Accounts', 'approver_role' => 'Accounts User'], ['name' => 'Big ones', 'approver_role' => 'Finance Controller', 'amount_from' => '1']], 'item');
    $doc = makeDocument($this->acme, $this->ahd, ['name' => 'Washer']);   // the test record borrows the item type and has no value
    ($this->do)(fn () => app(ApprovalService::class)->submit($doc, $this->purchase));

    $levels = Approval::withoutGlobalScopes()->where('approvable_type', $doc->getMorphClass())->where('approvable_id', $doc->id)->get();

    expect($levels)->toHaveCount(1)->and($levels[0]->level_name)->toBe('Accounts');
});

it('keeps every level that was configured before the threshold existed', function () {
    ($this->chain)([['name' => 'A', 'approver_role' => 'Accounts User'], ['name' => 'B', 'approver_role' => 'Finance Controller']]);
    $po = ($this->po)('1');

    ($this->submit)($po);

    expect(($this->levelsOf)($po))->toHaveCount(2)
        ->and(ApprovalLevel::withoutGlobalScopes()->whereNotNull('amount_from')->count())->toBe(0);   // nothing has a threshold unless one was set
});

it('sets the threshold from the approval levels screen, only for documents that have a value', function () {
    $screen = fn () => Livewire::actingAs($this->admin)->test(ApprovalLevels::class);

    $screen()->set('documentType', 'purchase_order')->call('addLevel')->call('addLevel')
        ->set('levels.0.approver_role', 'Accounts User')
        ->set('levels.1.approver_role', 'Finance Controller')->set('levels.1.amount_from', '100000')
        ->call('save')->assertHasNoErrors();

    $saved = ApprovalLevel::withoutGlobalScopes()->where('document_type', 'purchase_order')->orderBy('level')->get();
    expect($saved->pluck('amount_from')->map(fn ($v) => $v === null ? null : (string) $v)->all())->toBe([null, '100000.00']);

    // it is shown again, and a bad figure is refused
    $screen()->set('documentType', 'purchase_order')->assertSet('levels.1.amount_from', '100000.00')->assertSee('Applies from');
    $screen()->set('documentType', 'purchase_order')->call('addLevel')->set('levels.0.approver_role', 'Accounts User')->set('levels.0.amount_from', 'a lot')->call('save')->assertHasErrors(['levels.0.amount_from']);
    $screen()->set('documentType', 'purchase_order')->call('addLevel')->set('levels.0.approver_role', 'Accounts User')->set('levels.0.amount_from', '-5')->call('save')->assertHasErrors(['levels.0.amount_from']);

    // a document with no value cannot be given a threshold
    $screen()->set('documentType', 'item')->call('addLevel')->set('levels.0.approver_role', 'Accounts User')->set('levels.0.amount_from', '5000')->call('save')->assertHasErrors(['levels.0.amount_from']);
    $screen()->set('documentType', 'item')->assertDontSee('Applies from');
});

it('lets only those who may configure approvals set it', function () {
    Livewire::actingAs($this->bde)->test(ApprovalLevels::class)->assertForbidden();
});

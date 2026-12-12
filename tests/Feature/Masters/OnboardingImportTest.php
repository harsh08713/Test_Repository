<?php

use App\Modules\Masters\Enums\ItemStage;
use App\Modules\Masters\Enums\LedgerType;
use App\Modules\Masters\Http\Livewire\Imports\ItemImport;
use App\Modules\Masters\Http\Livewire\Imports\LedgerImport;
use App\Modules\Masters\Http\Livewire\Imports\RateImport;
use App\Modules\Masters\Models\Item;
use App\Modules\Masters\Models\Ledger;
use App\Modules\Masters\Models\Rate;
use App\Modules\Shared\Enums\ApprovalStatus;
use App\Modules\Shared\Enums\ImportStatus;
use App\Modules\Shared\Http\Livewire\ApprovalInbox;
use App\Modules\Shared\Imports\ImportedRecords;
use App\Modules\Shared\Imports\ImporterRegistry;
use App\Modules\Shared\Imports\ImportRunner;
use App\Modules\Shared\Models\ImportBatch;
use App\Modules\Shared\Models\ImportBatchRecord;
use App\Modules\Shared\Models\Scopes\Tenancy;
use App\Modules\Shared\Notifications\ApprovalRequestedNotification;
use App\Modules\Shared\Tenancy\TenantContext;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

/*
| M0 onboarding imports: ledgers, items and rates from a spreadsheet, as drafts, then sent for approval (and approved) as a batch.
*/

const M0_LEDGER_HEADINGS = ['Type', 'Name', 'GSTIN', 'Address', 'City', 'State', 'PIN Code', 'Contact Person', 'Contact Mobile', 'Credit Days', 'Bank Name', 'Account Number', 'IFSC'];

const M0_ITEM_HEADINGS = ['Name', 'Item Group', 'Base Unit', 'Other Units', 'HSN Code', 'GST Rate', 'Standard Cost', 'Item Code', 'Aliases'];

const M0_RATE_HEADINGS = ['Item', 'Branch', 'Unit', 'Rate', 'Effective From'];

beforeEach(function () {
    Storage::fake('local');

    $this->acme = makeCompany('ACME');
    $this->globex = makeCompany('GLOBEX');
    seedDefaults($this->acme);
    seedDefaults($this->globex);
    $this->ahd = makeLocation($this->acme, 'AHD');
    $this->mum = makeLocation($this->acme, 'MUM');
    makeLocation($this->globex, 'NYC');
    itemGroupId($this->acme, 'RM', 'Raw Material');

    $this->admin = makeUser(['Company Admin'], [$this->acme]);
    $this->accounts = makeUser(['Accounts User'], [$this->acme]);
    $this->purchase = makeUser(['Purchase User'], [$this->acme]);
    $this->approver = makeUser(['Approver'], [$this->acme]);
    $this->ahdOnly = makeUser(['Accounts User'], [$this->acme], [$this->ahd]);

    $this->gstin = gstinFor('24', 'AAACS1234F');
});

/** @param  list<list<string>>  $rows */
function m0Import(string $page, $user, array $headings, array $rows, bool $confirm = true)
{
    $component = Livewire::actingAs($user)->test($page)
        ->set('file', spreadsheetUpload($headings, $rows, 'xlsx', 'onboarding'))->call('uploadAndCheck');

    return $confirm ? $component->call('confirmImport') : $component;
}

function m0Batch(): ImportBatch
{
    return ImportBatch::withoutGlobalScopes(Tenancy::SCOPES)->latest('id')->firstOrFail();
}

/** @return list<list<string>> two customers and a supplier */
function m0Ledgers(string $gstin): array
{
    return [
        ['Customer', 'Shree Ganesh Traders', $gstin, '12 Ashram Road', 'Ahmedabad', '', '380009', 'Meera Shah', '9876543210', '30', '', '', ''],
        ['Customer', 'Walk-in Counter', '', '1 Station Road', 'Ahmedabad', 'Gujarat', '380002', 'Counter Desk', '9876500001', '', '', '', ''],
        ['Supplier', 'Ahmedabad Steel Corporation', '', 'Plot 4, GIDC Naroda', 'Ahmedabad', 'Gujarat', '382330', 'Ravi Patel', '9898989898', '45', '', '', ''],
    ];
}

function m0Ledger(int $companyId, string $name): ?Ledger
{
    return Ledger::withoutGlobalScopes(Tenancy::SCOPES)->where('company_id', $companyId)->where('name', $name)->first();
}

// ======================================================================================================
// Registration and access
// ======================================================================================================

it('registers the three onboarding importers with their own import permission', function () {
    $registry = app(ImporterRegistry::class);

    expect($registry->get('ledgers')->permission())->toBe('ledger.import')
        ->and($registry->get('items')->permission())->toBe('item.import')
        ->and($registry->get('rates')->permission())->toBe('rate.import');
});

it('opens the import pages only for people who may import, and gives each a template', function () {
    $this->actingAs($this->admin)->get(route('masters.ledgers.import'))->assertOk()->assertSee('Download template');
    $this->actingAs($this->admin)->get(route('masters.items.import'))->assertOk();
    $this->actingAs($this->admin)->get(route('masters.rates.import'))->assertOk();
    $this->actingAs($this->admin)->get(route('imports.template', 'ledgers'))->assertOk();

    $this->actingAs($this->approver)->get(route('masters.ledgers.import'))->assertForbidden();
    $this->actingAs($this->approver)->get(route('imports.template', 'items'))->assertForbidden();

    // the default grants: Accounts imports ledgers and rates, Purchase imports ledgers (suppliers) and items
    expect($this->accounts->can('ledger.import'))->toBeTrue()->and($this->accounts->can('rate.import'))->toBeTrue()
        ->and($this->purchase->can('ledger.import'))->toBeTrue()->and($this->purchase->can('item.import'))->toBeTrue()
        ->and($this->purchase->can('rate.import'))->toBeFalse();
});

it('shows the import button on a list only to someone who may import', function () {
    $this->actingAs($this->admin)->get(route('masters.ledgers.index'))->assertSee(route('masters.ledgers.import'), false);
    $this->actingAs($this->approver)->get(route('masters.ledgers.index'))->assertDontSee(route('masters.ledgers.import'), false);
});

// ======================================================================================================
// Ledgers
// ======================================================================================================

it('checks a ledger file without saving anything, then imports drafts through LedgerService', function () {
    m0Import(LedgerImport::class, $this->admin, M0_LEDGER_HEADINGS, m0Ledgers($this->gstin), confirm: false)
        ->assertSee('New customer: Shree Ganesh Traders');

    expect(m0Batch())->status->toBe(ImportStatus::Checked)->created_count->toBe(3)
        ->and(m0Ledger($this->acme->id, 'Shree Ganesh Traders'))->toBeNull();

    Livewire::actingAs($this->admin)->test(LedgerImport::class)->call('confirmImport');

    $ganesh = m0Ledger($this->acme->id, 'Shree Ganesh Traders');
    expect(m0Batch())->status->toBe(ImportStatus::Completed)->created_count->toBe(3)
        ->and($ganesh->approval_status)->toBe(ApprovalStatus::Draft)
        ->and($ganesh->ledger_type)->toBe(LedgerType::Customer)
        ->and($ganesh->customer_kind)->toBe('b2b')
        ->and($ganesh->pan)->toBe('AAACS1234F')                                         // from the GSTIN
        ->and($ganesh->addresses()->first()->state_id)->toBe(stateId($this->acme, '24'))  // the state from the GSTIN
        ->and($ganesh->contacts()->first()->mobile)->toBe('9876543210')
        ->and(m0Ledger($this->acme->id, 'Walk-in Counter')->customer_kind)->toBe('b2c')
        ->and(m0Ledger($this->acme->id, 'Ahmedabad Steel Corporation')->ledger_type)->toBe(LedgerType::Supplier)
        ->and(ImportBatchRecord::query()->where('import_batch_id', m0Batch()->id)->count())->toBe(3);
});

it('imports nothing twice: a re-uploaded file is all “already a ledger”, and the same name in one file is an error', function () {
    m0Import(LedgerImport::class, $this->admin, M0_LEDGER_HEADINGS, m0Ledgers($this->gstin));

    m0Import(LedgerImport::class, $this->admin, M0_LEDGER_HEADINGS, m0Ledgers($this->gstin), confirm: false)->assertSee('Already a ledger');
    expect(m0Batch())->created_count->toBe(0)->unchanged_count->toBe(3);

    // the same GSTIN under another name is the same ledger
    $renamed = [['Customer', 'Ganesh Traders (new name)', $this->gstin, '', '', '', '', '', '', '', '', '', '']];
    m0Import(LedgerImport::class, $this->admin, M0_LEDGER_HEADINGS, $renamed, confirm: false);
    expect(m0Batch())->unchanged_count->toBe(1);

    $twice = [['Supplier', 'Kalpana Packaging', '', '', '', '', '', '', '', '', '', '', ''], ['Supplier', 'KALPANA  packaging', '', '', '', '', '', '', '', '', '', '', '']];
    m0Import(LedgerImport::class, $this->admin, M0_LEDGER_HEADINGS, $twice, confirm: false)->assertSee('row 2 of this file');
    expect(m0Batch())->created_count->toBe(1)->error_count->toBe(1);
});

it('lets Purchase import suppliers only, and keeps bank details from people who may not see them', function () {
    m0Import(LedgerImport::class, $this->purchase, M0_LEDGER_HEADINGS, m0Ledgers($this->gstin), confirm: false)
        ->assertSee('You may not create customer ledgers');
    expect(m0Batch())->created_count->toBe(1)->error_count->toBe(2);

    $withBank = [['Supplier', 'Kalpana Packaging', '', '', '', '', '', '', '', '', 'State Bank of India', '123456789012', 'SBIN0001234']];
    m0Import(LedgerImport::class, $this->purchase, M0_LEDGER_HEADINGS, $withBank, confirm: false)->assertSee('You may not enter bank details');

    m0Import(LedgerImport::class, $this->accounts, M0_LEDGER_HEADINGS, $withBank);
    $bank = m0Ledger($this->acme->id, 'Kalpana Packaging')->bankDetail()->first();
    expect($bank->account_last4)->toBe('9012')->and($bank->ifsc)->toBe('SBIN0001234');
});

it('refuses a row whose details the ledger form would refuse, and says why', function () {
    $bad = [['Customer', 'No GST Industries', '', '', '', '', '', '', '', '', '', '', '']];
    $bad[0][2] = '24AAACS1234F1Z9';   // wrong check character
    m0Import(LedgerImport::class, $this->admin, M0_LEDGER_HEADINGS, $bad, confirm: false);

    expect(m0Batch())->error_count->toBe(1)->created_count->toBe(0);

    $unknown = [['Debtor', 'Typo Traders', '', '', '', 'Gujrat', '380009', '', '', '', '', '', '']];
    m0Import(LedgerImport::class, $this->admin, M0_LEDGER_HEADINGS, $unknown, confirm: false)->assertSee('State “Gujrat”');
});

// ======================================================================================================
// Items
// ======================================================================================================

it('imports items through both stages for someone who works both desks, and leaves an incomplete one with Purchase', function () {
    $rows = [
        ['Hex Bolt M10 x 50', 'Raw Material', 'NOS', 'BOX=100', '73181500', '18', '4.50', 'FB-M10-50', 'M10 bolt; Bolt 10x50'],
        ['Washer M10', 'RM', 'Nos', '', '', '', '', '', ''],
    ];
    Exceptions::fake();
    m0Import(ItemImport::class, $this->admin, M0_ITEM_HEADINGS, $rows);
    Exceptions::assertNothingReported();   // a row that stops the import is reported, never just rejected

    $bolt = Item::withoutGlobalScopes(Tenancy::SCOPES)->where('company_id', $this->acme->id)->where('name', 'Hex Bolt M10 x 50')->firstOrFail();
    $washer = Item::withoutGlobalScopes(Tenancy::SCOPES)->where('company_id', $this->acme->id)->where('name', 'Washer M10')->firstOrFail();

    expect($bolt->workflow_stage)->toBe(ItemStage::InventoryPending)->and($bolt->code)->toBe('FB-M10-50')
        ->and($bolt->aliases()->pluck('alias')->sort()->values()->all())->toBe(['Bolt 10x50', 'M10 bolt'])
        ->and($bolt->uoms()->count())->toBe(1)
        ->and((string) $bolt->standard_cost)->toStartWith('4.5')
        ->and($bolt->approval_status)->toBe(ApprovalStatus::Draft)
        ->and($washer->workflow_stage)->toBe(ItemStage::PurchaseDraft)
        ->and(m0Batch()->summary['counters'])->toMatchArray(['with_inventory' => 1, 'with_purchase' => 1, 'coded' => 1, 'other_units' => 1]);

    // again: both already items (by name), nothing new
    m0Import(ItemImport::class, $this->admin, M0_ITEM_HEADINGS, $rows, confirm: false);
    expect(m0Batch())->unchanged_count->toBe(2)->created_count->toBe(0);
});

it('keeps Inventory’s part from Purchase, and refuses an unknown group or unit', function () {
    $rows = [['Hex Bolt M12', 'RM', 'NOS', '', '73181500', '18', '', 'FB-M12', '']];
    m0Import(ItemImport::class, $this->purchase, M0_ITEM_HEADINGS, $rows, confirm: false)->assertSee('Inventory’s part');

    $rows = [['Hex Bolt M12', 'Fasteners', 'FURLONGS', '', '', '', '', '', '']];
    m0Import(ItemImport::class, $this->purchase, M0_ITEM_HEADINGS, $rows, confirm: false)
        ->assertSee('Item Group “Fasteners”')->assertSee('Base Unit “FURLONGS”');

    $rows = [['Hex Bolt M12', 'RM', 'NOS', '', '73181500', '18', '', '', '']];
    m0Import(ItemImport::class, $this->purchase, M0_ITEM_HEADINGS, $rows);
    expect(Item::withoutGlobalScopes(Tenancy::SCOPES)->where('name', 'Hex Bolt M12')->value('workflow_stage'))->toBe(ItemStage::InventoryPending);
});

// ======================================================================================================
// Rates
// ======================================================================================================

it('imports rates for approved items, one per branch for ALL, only in the uploader’s branches', function () {
    $bolt = makeUsableItem($this->acme, 'Hex Bolt M10');
    makeUsableItem($this->acme, 'Not approved yet')->forceFill(['approval_status' => 'draft'])->saveQuietly();

    $rows = [
        [$bolt->code, 'ALL', '', '6.25', '01-04-2026'],
        ['Not approved yet', 'AHD', '', '9', ''],
    ];
    m0Import(RateImport::class, $this->accounts, M0_RATE_HEADINGS, $rows)->assertSee('approved, active item');

    $rates = Rate::withoutGlobalScopes(Tenancy::SCOPES)->where('item_id', $bolt->id)->get();
    expect($rates)->toHaveCount(2)
        ->and($rates->pluck('location_id')->sort()->values()->all())->toBe([$this->ahd->id, $this->mum->id])
        ->and($rates->every(fn (Rate $r) => $r->approval_status === ApprovalStatus::Draft && $r->effective_from->toDateString() === '2026-04-01'))->toBeTrue()
        ->and(m0Batch()->summary['counters']['rates'])->toBe(2);

    // the same file again adds nothing; a branch the person does not work in is refused
    m0Import(RateImport::class, $this->accounts, M0_RATE_HEADINGS, [$rows[0]], confirm: false)->assertSee('Already a rate');
    m0Import(RateImport::class, $this->ahdOnly, M0_RATE_HEADINGS, [[$bolt->code, 'MUM', '', '7', '']], confirm: false)->assertSee('Branch “MUM”');
    m0Import(RateImport::class, $this->ahdOnly, M0_RATE_HEADINGS, [[$bolt->code, 'ALL', '', '7', '02-04-2026']]);
    expect(Rate::withoutGlobalScopes(Tenancy::SCOPES)->where('item_id', $bolt->id)->where('rate', '7')->pluck('location_id')->all())->toBe([$this->ahd->id]);
});

// ======================================================================================================
// The import runs where nobody is signed in
// ======================================================================================================

it('applies the uploader’s own rights when the import runs with nobody signed in', function () {
    m0Import(LedgerImport::class, $this->purchase, M0_LEDGER_HEADINGS, m0Ledgers($this->gstin), confirm: false);
    $batch = m0Batch();

    Auth::forgetGuards();
    app(TenantContext::class)->flush();

    app(ImportRunner::class)->requestApply($batch);

    expect($batch->fresh())->status->toBe(ImportStatus::Completed)->created_count->toBe(1)->error_count->toBe(2)
        ->and(m0Ledger($this->acme->id, 'Ahmedabad Steel Corporation'))->not->toBeNull()
        ->and(m0Ledger($this->acme->id, 'Shree Ganesh Traders'))->toBeNull();
});

// ======================================================================================================
// Sending the batch for approval, and approving it
// ======================================================================================================

it('sends a whole import for approval in one click and tells each approver once', function () {
    m0Import(LedgerImport::class, $this->admin, M0_LEDGER_HEADINGS, m0Ledgers($this->gstin));
    Notification::fake();

    Livewire::actingAs($this->admin)->test(LedgerImport::class)->call('sendForApproval')->assertSee('3 sent for approval');

    expect(Ledger::withoutGlobalScopes(Tenancy::SCOPES)->where('company_id', $this->acme->id)->where('approval_status', 'pending')->count())->toBe(3);

    Notification::assertSentToTimes($this->approver, ApprovalRequestedNotification::class, 1);
    Notification::assertSentTo($this->approver, ApprovalRequestedNotification::class, fn ($n) => str_contains($n->title, '3 ledgers'));

    // nothing left to send
    Livewire::actingAs($this->admin)->test(LedgerImport::class)->call('sendForApproval')->assertSee('0 sent for approval');
});

it('keeps a ledger the approval would refuse as a draft, and names what it lacks', function () {
    $rows = [['Customer', 'Counter Sales', '', '', '', '', '', '', '', '', '', '', '']];
    m0Import(LedgerImport::class, $this->admin, M0_LEDGER_HEADINGS, $rows);

    expect(app(ImportedRecords::class)->standing(m0Batch()))->toMatchArray(['total' => 1, 'draft' => 0, 'not_ready' => 1]);

    Livewire::actingAs($this->admin)->test(LedgerImport::class)->call('sendForApproval')
        ->assertSee('0 sent for approval')->assertSee('at least one contact');

    expect(m0Ledger($this->acme->id, 'Counter Sales')->approval_status)->toBe(ApprovalStatus::Draft);
});

it('skips an item that is not ready and says why', function () {
    $rows = [
        ['Hex Bolt M10 x 50', 'RM', 'NOS', '', '73181500', '18', '', 'FB-M10-50', ''],
        ['Washer M10', 'RM', 'NOS', '', '', '', '', '', ''],
    ];
    m0Import(ItemImport::class, $this->admin, M0_ITEM_HEADINGS, $rows);

    Livewire::actingAs($this->admin)->test(ItemImport::class)->call('sendForApproval')
        ->assertSee('1 sent for approval')->assertSee('still with Purchase');

    expect(Item::withoutGlobalScopes(Tenancy::SCOPES)->where('code', 'FB-M10-50')->first()->approval_status)->toBe(ApprovalStatus::Pending);
});

it('lets an approver approve the whole import from the inbox, each record on its own, and never the uploader', function () {
    m0Import(LedgerImport::class, $this->admin, M0_LEDGER_HEADINGS, m0Ledgers($this->gstin));
    Livewire::actingAs($this->admin)->test(LedgerImport::class)->call('sendForApproval');
    $batch = m0Batch();

    // maker–checker: the person who sent them cannot approve them
    expect(app(ImportedRecords::class)->waitingFor($batch, $this->admin))->toHaveCount(0);

    Livewire::actingAs($this->approver)->test(ApprovalInbox::class)
        ->assertSee('onboarding.xlsx')->assertSee('Approve all 3')
        ->call('approveImport', $batch->id)->assertSee('3 approved');

    expect(Ledger::withoutGlobalScopes(Tenancy::SCOPES)->where('company_id', $this->acme->id)->where('approval_status', 'approved')->count())->toBe(3)
        ->and(m0Ledger($this->acme->id, 'Shree Ganesh Traders')->approvals()->latest('id')->first()->comment)->toContain('onboarding.xlsx');
});

it('never shows another company’s import in the inbox', function () {
    m0Import(LedgerImport::class, $this->admin, M0_LEDGER_HEADINGS, m0Ledgers($this->gstin));
    Livewire::actingAs($this->admin)->test(LedgerImport::class)->call('sendForApproval');

    $outsider = makeUser(['Approver'], [$this->globex]);
    Livewire::actingAs($outsider)->test(ApprovalInbox::class)->assertDontSee('onboarding.xlsx')
        ->call('approveImport', m0Batch()->id)->assertNotFound();
});

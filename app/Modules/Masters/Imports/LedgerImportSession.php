<?php

namespace App\Modules\Masters\Imports;

use App\Models\User;
use App\Modules\Masters\Enums\LedgerType;
use App\Modules\Masters\Models\AccountGroup;
use App\Modules\Masters\Models\District;
use App\Modules\Masters\Models\Ledger;
use App\Modules\Masters\Models\State;
use App\Modules\Masters\Services\LedgerService;
use App\Modules\Shared\Imports\ImportedRecords;
use App\Modules\Shared\Imports\ImportSession;
use App\Modules\Shared\Imports\ReadsCells;
use App\Modules\Shared\Imports\RowOutcome;
use App\Modules\Shared\Models\Scopes\Tenancy;
use App\Modules\Shared\Rules\Gstin;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * One pass over a ledger file for one company, on behalf of the person who uploaded it.
 *
 * A row becomes exactly the input the ledger form sends and goes through `LedgerService` (validate for the check, save for the
 * import), so an imported ledger obeys every rule a typed-in one does. On top of that the session applies what the form's page
 * decides: which **types** the uploader may create (`createOfType`) and whether they may enter **bank details**
 * (`ledger.view_sensitive`) — checked for the uploader, because the import runs later where nobody is signed in.
 *
 * Only new ledgers are made, as drafts: a ledger of the same type with the same name or GSTIN is "already a ledger" (unchanged), never updated.
 */
final class LedgerImportSession implements ImportSession
{
    use ReadsCells;

    /** What people call each type in their own files. */
    private const TYPE_WORDS = [
        'customer' => LedgerType::Customer, 'customers' => LedgerType::Customer, 'debtor' => LedgerType::Customer, 'sundry debtor' => LedgerType::Customer, 'sundry debtors' => LedgerType::Customer, 'buyer' => LedgerType::Customer, 'client' => LedgerType::Customer,
        'supplier' => LedgerType::Supplier, 'suppliers' => LedgerType::Supplier, 'vendor' => LedgerType::Supplier, 'creditor' => LedgerType::Supplier, 'sundry creditor' => LedgerType::Supplier, 'sundry creditors' => LedgerType::Supplier,
        'bank' => LedgerType::Bank, 'cash' => LedgerType::Cash, 'expense' => LedgerType::Expense, 'expenses' => LedgerType::Expense, 'general' => LedgerType::General,
    ];

    private const BANK_COLUMNS = ['bank_name', 'bank_branch', 'account_holder', 'account_type', 'account_number', 'ifsc'];

    private const ADDRESS_COLUMNS = ['address', 'address2', 'city', 'state', 'district', 'pin_code'];

    private ?User $uploader;

    private ?int $batchId;

    private LedgerService $ledgers;

    /** @var array<string, string> "type|name" or "type|GSTIN" => "CUS-00012 Shree Ganesh" for the company's ledgers */
    private array $existing = [];

    /** @var array<string, int> the same keys => the row of this file that used them */
    private array $seen = [];

    /** @var array<string, int> state name / code / GST code (normalised) => id */
    private array $states = [];

    /** @var array<string, int|null> "stateId|district" => id (null = not found or not unique) */
    private array $districts = [];

    /** @var array<string, array<string, int>> type => group name or code (normalised) => id, only the groups the type may use */
    private array $groups = [];

    /** @var array<string, bool> type => may the uploader create it */
    private array $mayCreate = [];

    private bool $mayBank = false;

    /** @var array<string, int> */
    private array $counters = ['already_ledgers' => 0, 'customers' => 0, 'suppliers' => 0, 'other_ledgers' => 0, 'bank_details' => 0];

    /** @param  array<string, mixed>  $options */
    public function __construct(private readonly int $companyId, ?int $userId, array $options)
    {
        $this->ledgers = app(LedgerService::class);
        $this->uploader = $userId === null ? null : User::query()->where('is_active', true)->find($userId);
        $this->batchId = is_numeric($options['_batch_id'] ?? null) ? (int) $options['_batch_id'] : null;

        if ($this->uploader === null) {
            return;
        }

        $this->mayBank = $this->uploader->can('ledger.view_sensitive');

        foreach (LedgerType::cases() as $type) {
            $this->mayCreate[$type->value] = Gate::forUser($this->uploader)->allows('createOfType', [Ledger::class, $type]);
        }

        // Every ledger of the company, deleted ones too (their name still blocks a new one): duplicates are judged company-wide.
        foreach (Ledger::withoutGlobalScopes(Tenancy::SCOPES)->withTrashed()->where('company_id', $companyId)->get(['code', 'name', 'gstin', 'ledger_type']) as $ledger) {
            $type = $ledger->ledger_type->value;
            $label = trim($ledger->code.' '.$ledger->name);
            $this->existing[$type.'|'.$this->identity($ledger->name)] = $label;

            if ($ledger->gstin !== null && $ledger->gstin !== '') {
                $this->existing[$type.'|'.strtoupper($ledger->gstin)] = $label;
            }
        }

        foreach (State::withoutGlobalScopes(Tenancy::SCOPES)->where('company_id', $companyId)->where('status', 'active')->get(['id', 'code', 'gst_code', 'name']) as $state) {
            foreach ([$state->name, $state->code, (string) $state->gst_code] as $key) {
                $this->states[$this->identity((string) $key)] = (int) $state->id;
            }
        }
    }

    public function prepareChunk(array $rows): void {}

    public function process(int $rowNumber, array $cells, bool $apply, ?int $userId): RowOutcome
    {
        if ($this->uploader === null) {
            return RowOutcome::error('The person who uploaded this file is no longer an active user, so it cannot be imported.');
        }

        $cell = fn (string $key): string => (string) ($cells[$key] ?? '');
        $errors = [];

        // ---- type, and whether this person may create it ----
        $type = self::TYPE_WORDS[$this->identity($cell('type'))] ?? null;

        if ($type === null) {
            return RowOutcome::error("Type “{$cell('type')}” is not one of Customer, Supplier, Bank, Cash, Expense or General.");
        }

        if (! ($this->mayCreate[$type->value] ?? false)) {
            return RowOutcome::error("You may not create {$this->plural($type)}. Leave such rows out (Accounts imports them).");
        }

        // ---- account group ----
        $groupId = $this->ledgers->defaultGroupId($type);
        if ($cell('group') !== '') {
            $groupId = $this->groupsFor($type)[$this->identity($cell('group'))] ?? null;

            if ($groupId === null) {
                $errors[] = "Account Group “{$cell('group')}” is not an active group a ".strtolower($type->label()).' ledger may be filed under.';
            }
        }

        // ---- the address: one billing and shipping address, its state from the GSTIN when not given ----
        $gstin = strtoupper(str_replace(' ', '', $cell('gstin')));
        $addresses = [];

        if ($this->anyFilled($cells, self::ADDRESS_COLUMNS)) {
            $stateId = null;

            if ($cell('state') !== '') {
                $stateId = $this->states[$this->identity($cell('state'))] ?? null;

                if ($stateId === null) {
                    $errors[] = "State “{$cell('state')}” is not one of the company’s states. Use the names under Masters → Geography → States.";
                }
            } elseif (Gstin::hasValidFormat($gstin)) {
                $stateId = $this->states[$this->identity(Gstin::stateCode($gstin))] ?? null;
            }

            $districtId = null;
            if ($cell('district') !== '' && $stateId !== null) {
                $districtId = $this->district($stateId, $cell('district'));

                if ($districtId === null) {
                    $errors[] = "District “{$cell('district')}” was not found in that state.";
                }
            }

            $addresses[] = [
                'label' => 'Main', 'is_billing' => true, 'is_shipping' => true, 'is_default_billing' => true, 'is_default_shipping' => true,
                'line1' => $cell('address'), 'line2' => $cell('address2'), 'city' => $cell('city'),
                'state_id' => $stateId === null ? '' : (string) $stateId, 'district_id' => $districtId === null ? '' : (string) $districtId,
                'pin_code' => $cell('pin_code'), 'gstin' => '', 'phone' => '',
            ];
        }

        // ---- one contact ----
        $contacts = [];
        if ($this->anyFilled($cells, ['contact_person', 'contact_designation', 'contact_mobile', 'contact_email'])) {
            $contacts[] = [
                'name' => $cell('contact_person'), 'designation' => $cell('contact_designation'), 'phone' => '',
                'mobile' => $cell('contact_mobile'), 'email' => $cell('contact_email'), 'is_primary' => true,
            ];
        }

        // ---- bank details: only for a type that has them, and only from someone allowed to see them ----
        $bank = null;
        if ($this->anyFilled($cells, self::BANK_COLUMNS)) {
            if (! $type->allowsBankDetails()) {
                $errors[] = 'A '.strtolower($type->label()).' ledger has no bank details: leave the bank columns empty.';
            } elseif (! $this->mayBank) {
                $errors[] = 'You may not enter bank details: leave the bank columns empty (Accounts adds them on the ledger’s page).';
            } else {
                $bank = [
                    'bank_name' => $cell('bank_name'), 'branch' => $cell('bank_branch'), 'account_holder' => $cell('account_holder'),
                    'account_type' => str_replace(' ', '_', $this->identity($cell('account_type'))), 'account_number' => $cell('account_number'), 'ifsc' => $cell('ifsc'),
                ];
            }
        }

        if ($errors !== []) {
            return RowOutcome::error($errors);
        }

        // ---- B2B unless said otherwise when there is a GSTIN ----
        $kind = '';
        if ($type === LedgerType::Customer) {
            $kind = $cell('customer_kind') !== '' ? $this->identity($cell('customer_kind')) : ($gstin !== '' ? 'b2b' : 'b2c');
        }

        $input = [
            'ledger' => [
                'code' => $cell('code'), 'name' => $cell('name'), 'legal_name' => $cell('legal_name'), 'account_group_id' => (string) ($groupId ?? ''),
                'customer_kind' => $kind, 'gstin' => $gstin, 'pan' => $cell('pan') !== '' ? $cell('pan') : (Gstin::hasValidFormat($gstin) ? Gstin::pan($gstin) : ''),
                'email' => $cell('email'), 'phone' => $cell('phone'), 'credit_days' => $cell('credit_days'), 'credit_limit' => $this->number($cell('credit_limit')),
                'lead_time_days' => $cell('lead_time_days'), 'payment_preferences' => [], 'status' => 'active', 'remarks' => $cell('remarks'),
            ],
            'addresses' => $addresses,
            'contacts' => $contacts,
            'bank' => $bank,
        ];

        // ---- duplicates first (the form's own unique rule would otherwise call a re-uploaded row an error):
        //      already in the company = unchanged, earlier in this file = an error ----
        $keys = [];
        if ($cell('name') !== '') {
            $keys[] = $type->value.'|'.$this->identity($cell('name'));
        }
        if ($gstin !== '') {
            $keys[] = $type->value.'|'.$gstin;
        }

        foreach ($keys as $key) {
            if (isset($this->seen[$key])) {
                return RowOutcome::error("The same name or GSTIN is on row {$this->seen[$key]} of this file. Keep one of them.");
            }
        }

        foreach ($keys as $key) {
            if (isset($this->existing[$key])) {
                $this->counters['already_ledgers']++;
                $this->remember($keys, $rowNumber);

                return RowOutcome::unchanged("Already a ledger: {$this->existing[$key]}");
            }
        }

        // ---- exactly the rules of the ledger form ----
        try {
            $data = $this->ledgers->validate($type, $input, null, $this->uploader);
        } catch (ValidationException $e) {
            return RowOutcome::error($this->messages($e->errors()));
        }

        if ($apply) {
            try {
                $ledger = $this->ledgers->save($type, $input, null, $this->uploader);
            } catch (ValidationException $e) {
                return RowOutcome::error($this->messages($e->errors()));
            }

            if ($this->batchId !== null) {
                app(ImportedRecords::class)->remember($this->batchId, $ledger, $rowNumber);
            }
        }

        // Only now — the row has succeeded — does it affect the rows after it.
        $this->remember($keys, $rowNumber);
        $this->counters[match ($type) {
            LedgerType::Customer => 'customers',
            LedgerType::Supplier => 'suppliers',
            default => 'other_ledgers',
        }]++;
        if ($data['bank'] !== null) {
            $this->counters['bank_details']++;
        }

        $where = $addresses === [] ? '' : ', '.($cell('city') !== '' ? $cell('city') : 'address given');

        return RowOutcome::created('New '.strtolower($type->label()).": {$data['ledger']['name']}".($data['ledger']['code'] !== null ? " ({$data['ledger']['code']})" : '').$where.' — a draft');
    }

    public function counters(): array
    {
        return $this->counters;
    }

    // ---- helpers ----------------------------------------------------------------------------------------------

    /** @param  list<string>  $keys */
    private function remember(array $keys, int $rowNumber): void
    {
        foreach ($keys as $key) {
            $this->seen[$key] ??= $rowNumber;
        }
    }

    /**
     * @param  array<string, string>  $cells
     * @param  list<string>  $columns
     */
    private function anyFilled(array $cells, array $columns): bool
    {
        foreach ($columns as $column) {
            if (($cells[$column] ?? '') !== '') {
                return true;
            }
        }

        return false;
    }

    /** @return array<string, int> the groups a ledger of this type may be filed under, by name and by code */
    private function groupsFor(LedgerType $type): array
    {
        if (! isset($this->groups[$type->value])) {
            $this->groups[$type->value] = [];
            $allowed = array_keys($this->ledgers->groupOptions($type));

            foreach (AccountGroup::query()->whereIn('id', $allowed)->get(['id', 'code', 'name']) as $group) {
                $this->groups[$type->value][$this->identity($group->name)] ??= (int) $group->id;

                if (trim((string) $group->code) !== '') {
                    $this->groups[$type->value][$this->identity((string) $group->code)] = (int) $group->id;
                }
            }
        }

        return $this->groups[$type->value];
    }

    private function district(int $stateId, string $name): ?int
    {
        $key = $stateId.'|'.$this->identity($name);

        if (! array_key_exists($key, $this->districts)) {
            $matches = District::withoutGlobalScopes(Tenancy::SCOPES)->where('company_id', $this->companyId)->where('state_id', $stateId)
                ->where('status', 'active')->where('name', $name)->limit(2)->pluck('id');

            $this->districts[$key] = $matches->count() === 1 ? (int) $matches->first() : null;
        }

        return $this->districts[$key];
    }

    private function plural(LedgerType $type): string
    {
        return strtolower($type->label()).' ledgers';
    }
}

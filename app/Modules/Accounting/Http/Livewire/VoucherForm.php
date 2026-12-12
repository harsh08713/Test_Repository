<?php

namespace App\Modules\Accounting\Http\Livewire;

use App\Modules\Accounting\Enums\VoucherType;
use App\Modules\Accounting\Models\Voucher;
use App\Modules\Accounting\Services\BillBook;
use App\Modules\Accounting\Services\FinancialYears;
use App\Modules\Accounting\Services\Outstanding;
use App\Modules\Accounting\Services\VoucherService;
use App\Modules\CRM\Exceptions\FieldRuleException;
use App\Modules\Finance\Models\CostCenter;
use App\Modules\Masters\Enums\LedgerType;
use App\Modules\Masters\Models\Ledger;
use App\Modules\Masters\Services\LedgerLookup;
use App\Modules\Shared\Models\Location;
use App\Modules\Shared\Tenancy\TenantContext;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * Enter (or change a draft of) a voucher. A payment, receipt or contra is **quick entry**: the cash or bank account once, then the accounts and amounts on the
 * other side; a journal and opening balances are typed debit by credit. The totals shown are the form's arithmetic only — VoucherService checks and works
 * out everything again on save, whatever was sent.
 *
 * A line on a customer or supplier also says what it does to bills (A2): a line that charges the party may enter a new bill; a line that pays one is set
 * against the bills named here, the oldest bills first, or left on account. The open bills offered are the party's at the person's branches.
 */
#[Title('Voucher')]
class VoucherForm extends Component
{
    #[Locked]
    public ?int $voucherId = null;

    #[Locked]
    public string $kind = 'payment';

    public string $locationId = '';

    public string $voucherDate = '';

    public string $headLedgerId = '';

    public string $referenceNo = '';

    public string $referenceDate = '';

    public string $narration = '';

    /** @var list<array<string, mixed>> */
    public array $rows = [];

    public function mount(?string $type = null, ?int $editing = null): void
    {
        if ($editing !== null) {
            $voucher = Voucher::query()->with(['lines.ledger:id,code,name,ledger_type', 'lines.namedBills'])->findOrFail($editing);
            Gate::authorize('update', $voucher);

            $this->voucherId = $voucher->id;
            $this->kind = $voucher->voucher_type->value;
            $this->locationId = (string) $voucher->location_id;
            $this->voucherDate = $voucher->voucher_date->toDateString();
            $this->headLedgerId = (string) ($voucher->head_ledger_id ?? '');
            $this->referenceNo = (string) $voucher->reference_no;
            $this->referenceDate = (string) $voucher->reference_date?->toDateString();
            $this->narration = (string) $voucher->narration;
            $headed = $voucher->voucher_type->hasHead();

            $this->rows = $voucher->lines
                ->reject(fn ($l) => $headed && $l->line_no === 1)   // the head line is the cash / bank account above
                ->map(fn ($l) => [
                    'key' => Str::random(6), 'ledger_id' => (string) $l->ledger_id, 'ledger_label' => trim($l->ledger?->code.' · '.$l->ledger?->name), 'search' => '',
                    'amount' => $headed ? (string) (bccomp((string) $l->debit, '0', 2) > 0 ? $l->debit : $l->credit) : '',
                    'debit' => ! $headed && bccomp((string) $l->debit, '0', 2) > 0 ? (string) $l->debit : '',
                    'credit' => ! $headed && bccomp((string) $l->credit, '0', 2) > 0 ? (string) $l->credit : '',
                    'cost_center_id' => (string) ($l->cost_center_id ?? ''), 'narration' => (string) $l->narration,
                    'party' => in_array($l->ledger?->ledger_type?->value, ['customer', 'supplier'], true) ? $l->ledger->ledger_type->value : '',
                    'bill_mode' => (string) ($l->bill_mode ?? ''), 'bill_reference' => (string) ($l->bill_reference ?? ''),
                    'bill_date' => (string) $l->bill_date?->toDateString(), 'bill_due_date' => (string) $l->bill_due_date?->toDateString(),
                    'bills' => $l->namedBills->mapWithKeys(fn ($b) => [(string) $b->bill_id => (string) $b->amount])->all(),
                ])->values()->all();

            return;
        }

        $kind = VoucherType::tryFrom((string) $type);
        abort_if($kind === null, 404);
        Gate::authorize('create', [Voucher::class, $kind->value]);

        $this->kind = $kind->value;
        $this->voucherDate = now()->toDateString();
        $active = app(TenantContext::class)->activeLocationId();
        $this->locationId = $active !== null ? (string) $active : '';
        $this->rows = $kind->hasHead() ? [$this->blank()] : [$this->blank(), $this->blank()];
    }

    /** @return array<string, mixed> */
    private function blank(): array
    {
        return ['key' => Str::random(6), 'ledger_id' => '', 'ledger_label' => '', 'search' => '', 'amount' => '', 'debit' => '', 'credit' => '', 'cost_center_id' => '', 'narration' => '',
            'party' => '', 'bill_mode' => '', 'bill_reference' => '', 'bill_date' => '', 'bill_due_date' => '', 'bills' => []];
    }

    /** @return array<string, mixed> the bill fields of a row, emptied */
    private function noBill(): array
    {
        return ['bill_mode' => '', 'bill_reference' => '', 'bill_date' => '', 'bill_due_date' => '', 'bills' => []];
    }

    private function voucherType(): VoucherType
    {
        return VoucherType::from($this->kind);
    }

    public function addRow(): void
    {
        if (count($this->rows) < VoucherService::MAX_LINES) {
            $this->rows[] = $this->blank();
        }
    }

    public function removeRow(int $index): void
    {
        unset($this->rows[$index]);
        $this->rows = array_values($this->rows) ?: [$this->blank()];
    }

    public function pickLedger(int $index, int $id): void
    {
        $ledger = app(LedgerLookup::class)->usable($id);

        if ($ledger !== null && isset($this->rows[$index]) && $this->fits($ledger)) {
            $party = in_array($ledger->ledger_type->value, ['customer', 'supplier'], true) ? $ledger->ledger_type->value : '';
            $this->rows[$index] = [...$this->rows[$index], 'ledger_id' => (string) $ledger->id, 'ledger_label' => trim($ledger->code.' · '.$ledger->name), 'search' => '', 'party' => $party, ...$this->noBill()];
        }
    }

    public function clearLedger(int $index): void
    {
        if (isset($this->rows[$index])) {
            $this->rows[$index] = [...$this->rows[$index], 'ledger_id' => '', 'ledger_label' => '', 'search' => '', 'party' => '', ...$this->noBill()];
        }
    }

    public function save(VoucherService $service): void
    {
        $this->resetErrorBag();

        $input = [
            'voucher_type' => $this->kind, 'location_id' => $this->locationId, 'voucher_date' => $this->voucherDate, 'head_ledger_id' => $this->headLedgerId,
            'reference_no' => $this->referenceNo, 'reference_date' => $this->referenceDate, 'narration' => $this->narration, 'lines' => $this->rows,
        ];

        try {
            if ($this->voucherId !== null) {
                $voucher = Voucher::query()->findOrFail($this->voucherId);
                Gate::authorize('update', $voucher);
                $voucher = $service->update($voucher, $input, Auth::user());
            } else {
                Gate::authorize('create', [Voucher::class, $this->kind]);
                $voucher = $service->create($input, Auth::user());
            }
        } catch (ValidationException $e) {
            $this->setErrorBag($e->validator->errors());

            return;
        } catch (FieldRuleException $e) {
            $this->addError('form', $e->getMessage());

            return;
        }

        session()->flash('status', "Voucher {$voucher->voucher_number} is saved as a draft. Send it for approval when it is ready: it reaches the books once someone else approves it.");
        $this->redirectRoute('accounts.vouchers.show', $voucher, navigate: false);
    }

    public function render(LedgerLookup $lookup, FinancialYears $years): View
    {
        $type = $this->voucherType();
        $results = [];

        foreach ($this->rows as $i => $row) {
            if (($row['ledger_id'] ?? '') === '' && trim($row['search'] ?? '') !== '') {
                $results[$i] = $lookup->search(null, $row['search'], 12)->filter(fn (Ledger $l) => $this->fits($l))->take(6)
                    ->map(fn (Ledger $l) => ['id' => $l->id, 'label' => trim($l->code.' · '.$l->name), 'type' => $l->ledger_type->label()])->values()->all();
            }
        }

        $companyId = (int) app(TenantContext::class)->activeCompanyId();

        return view('accounts.voucher-form', [
            'type' => $type,
            'billing' => $this->billing($type, $companyId),
            'editing' => $this->voucherId !== null,
            'branches' => Location::query()->where('status', 'active')->orderBy('name')->pluck('name', 'id')->all(),
            'heads' => $type->hasHead() ? $lookup->search(LedgerType::Bank, '', 50)->concat($lookup->search(LedgerType::Cash, '', 50))->sortBy('name')->mapWithKeys(fn (Ledger $l) => [$l->id => $l->name])->all() : [],
            'costCenters' => CostCenter::query()->where('status', 'active')->orderBy('name')->pluck('name', 'id')->all(),
            'results' => $results,
            'totals' => $this->totals($type),
            'booksStart' => $years->booksStart($companyId),
            'max' => VoucherService::MAX_LINES,
        ]);
    }

    /**
     * For each row on a customer or supplier: whether it charges the party or pays it (from the side it is on), and — when it pays and names bills — the party's
     * open bills at the person's branches with what may still go against each (due less what other waiting vouchers reserved). Nothing here is trusted on save.
     *
     * @return array<int, array{role: string, side: string, bills: list<array<string, mixed>>}>
     */
    private function billing(VoucherType $type, int $companyId): array
    {
        $out = [];
        $user = Auth::user();
        $reach = app(TenantContext::class)->accessibleLocationIdsFor($user, $companyId);
        $figures = app(Outstanding::class);
        $money = fn (string $v): bool => preg_match('/^\d{1,13}(\.\d{1,2})?$/', str_replace([',', ' '], '', trim($v))) === 1 && bccomp(str_replace([',', ' '], '', trim($v)), '0', 2) > 0;

        foreach ($this->rows as $i => $row) {
            $party = (string) ($row['party'] ?? '');

            if ($party === '' || ($row['ledger_id'] ?? '') === '') {
                continue;
            }

            $isDebit = match (true) {
                $type === VoucherType::Payment => true,
                $type === VoucherType::Receipt => false,
                $money((string) ($row['debit'] ?? '')) => true,
                $money((string) ($row['credit'] ?? '')) => false,
                default => null,
            };

            if ($isDebit === null) {
                continue;
            }

            $role = (string) BillBook::roleOf($party, $isDebit);
            $side = (string) BillBook::sideForType($party);
            $bills = [];

            if ($role === 'pay' && ($row['bill_mode'] ?? '') === 'named') {
                $open = $figures->bills($companyId, $side, now()->toDateString(), $reach, ['ledger_id' => (int) $row['ledger_id']])->limit(60)->get();
                $reserved = $figures->reserved($open->pluck('id')->map(fn ($id) => (int) $id)->all(), $this->voucherId);

                foreach ($open as $b) {
                    $free = bcsub((string) $b->outstanding, $reserved[(int) $b->id] ?? '0.00', 2);
                    $bills[] = ['id' => (int) $b->id, 'number' => $b->bill_number, 'date' => (string) $b->bill_date, 'due' => (string) $b->due_date,
                        'outstanding' => (string) $b->outstanding, 'available' => bccomp($free, '0', 2) > 0 ? $free : '0.00', 'overdue' => (int) $b->days_overdue > 0];
                }
            }

            $out[$i] = ['role' => $role, 'side' => $side, 'bills' => $bills];
        }

        return $out;
    }

    /** Fill the named bills of a row oldest first, up to the row's amount (a suggestion the person may change). */
    public function fillOldest(int $index): void
    {
        $row = $this->rows[$index] ?? null;

        if ($row === null || ($row['ledger_id'] ?? '') === '' || ($row['party'] ?? '') === '') {
            return;
        }

        $typed = (string) ($row['amount'] ?? '');
        $typed = $typed !== '' ? $typed : ((string) ($row['credit'] ?? '') !== '' ? (string) $row['credit'] : (string) ($row['debit'] ?? ''));
        $amount = str_replace([',', ' '], '', trim($typed));
        $left = preg_match('/^\d{1,13}(\.\d{1,2})?$/', $amount) === 1 ? bcadd($amount, '0', 2) : '0.00';
        $filled = [];

        foreach (($this->billing($this->voucherType(), (int) app(TenantContext::class)->activeCompanyId())[$index]['bills'] ?? []) as $bill) {
            if (bccomp($left, '0', 2) <= 0) {
                break;
            }

            $take = bccomp($bill['available'], $left, 2) <= 0 ? $bill['available'] : $left;

            if (bccomp($take, '0', 2) > 0) {
                $filled[(string) $bill['id']] = $take;
                $left = bcsub($left, $take, 2);
            }
        }

        $this->rows[$index]['bills'] = $filled;
    }

    /** Can this account go on a line of this kind of voucher? (The service decides again on save.) */
    private function fits(Ledger $ledger): bool
    {
        $cash = in_array($ledger->ledger_type, [LedgerType::Cash, LedgerType::Bank], true);

        return match ($this->voucherType()) {
            VoucherType::Payment, VoucherType::Receipt, VoucherType::Journal => ! $cash,
            VoucherType::Contra => $cash && (string) $ledger->id !== $this->headLedgerId,
            VoucherType::Opening => true,
        };
    }

    /**
     * The form's own sums, for the person typing (nothing here is trusted on save).
     *
     * @return array{debit: string, credit: string, difference: string}
     */
    private function totals(VoucherType $type): array
    {
        $money = fn (string $v): string => preg_match('/^\d{1,13}(\.\d{1,2})?$/', $v = str_replace([',', ' '], '', trim($v))) === 1 ? $v : '0';
        $debit = $credit = '0.00';

        foreach ($this->rows as $row) {
            if ($type->hasHead()) {
                $debit = bcadd($debit, $money($row['amount'] ?? ''), 2);
            } else {
                $debit = bcadd($debit, $money($row['debit'] ?? ''), 2);
                $credit = bcadd($credit, $money($row['credit'] ?? ''), 2);
            }
        }

        if ($type->hasHead()) {
            $credit = $debit;
        }

        return ['debit' => $debit, 'credit' => $credit, 'difference' => bcsub($debit, $credit, 2)];
    }
}

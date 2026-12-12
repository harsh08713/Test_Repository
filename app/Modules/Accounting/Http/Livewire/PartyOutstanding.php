<?php

namespace App\Modules\Accounting\Http\Livewire;

use App\Models\User;
use App\Modules\Accounting\Models\Bill;
use App\Modules\Accounting\Models\CollectionLetter;
use App\Modules\Accounting\Services\BillBook;
use App\Modules\Accounting\Services\CollectionLetters;
use App\Modules\Accounting\Services\Outstanding;
use App\Modules\CRM\Exceptions\FieldRuleException;
use App\Modules\Masters\Models\Ledger;
use App\Modules\Shared\Support\Format;
use App\Modules\Shared\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;
use stdClass;
use Throwable;

/**
 * One customer's or supplier's bills (A2): their position, every open bill, money of theirs on account, what was set against what (and undoing it, with a
 * reason), setting money on account against bills (named or oldest first), and — for a customer — the collection letter (PDF or e-mail). At the person's
 * branches. Every write goes through `BillBook`, every figure comes from `Outstanding`.
 */
#[Title('Outstanding')]
class PartyOutstanding extends Component
{
    #[Locked]
    public int $ledgerId = 0;

    #[Locked]
    public string $side = '';

    /** The money being set against bills: source (line | return) and its id. */
    #[Locked]
    public string $settleSource = '';

    #[Locked]
    public int $settleId = 0;

    /** @var array<int|string, string> bill id => amount */
    public array $amounts = [];

    #[Locked]
    public int $undoing = 0;

    public string $undoReason = '';

    public bool $writingLetter = false;

    public string $letterNote = '';

    #[Locked]
    public string $notice = '';

    public function mount(Ledger $party): void
    {
        $side = BillBook::sideForType((string) $party->ledger_type->value);
        abort_if($side === null, 404);
        Gate::authorize('outstanding.side', $side);

        $this->ledgerId = (int) $party->getKey();
        $this->side = $side;
    }

    // ---- setting money against bills -------------------------------------------------------------------------------

    public function settleOldest(BillBook $book): void
    {
        $this->authoriseEdit();
        $this->resetErrorBag();

        try {
            $total = $book->settleOldestFirst($this->ledgerId, $this->actor());
        } catch (FieldRuleException $e) {
            $this->addError('settle', $e->getMessage());

            return;
        }

        $this->notice = bccomp($total, '0', 2) > 0
            ? '₹ '.Format::number($total, 2).' on account is now set against the oldest open bills.'
            : 'Nothing was set: there is no money on account, or no open bill it could go against.';
    }

    public function startSettle(string $source, int $id): void
    {
        $this->authoriseEdit();

        if (! in_array($source, ['line', 'return'], true)) {
            return;
        }

        $this->resetErrorBag();
        $this->settleSource = $source;
        $this->settleId = $id;
        $this->amounts = [];
        $this->undoing = 0;
        $this->writingLetter = false;
    }

    public function fillSettle(Outstanding $figures, TenantContext $tenant): void
    {
        $this->authoriseEdit();

        $money = $this->moneyRow($figures, $tenant);

        if ($money === null) {
            return;
        }

        $left = (string) $money->unallocated;
        $filled = [];

        foreach ($this->openBills($figures, $tenant) as $bill) {
            if (bccomp($left, '0', 2) <= 0) {
                break;
            }

            $take = bccomp($bill['available'], $left, 2) <= 0 ? $bill['available'] : $left;

            if (bccomp($take, '0', 2) > 0) {
                $filled[(string) $bill['id']] = $take;
                $left = bcsub($left, $take, 2);
            }
        }

        $this->amounts = $filled;
    }

    public function saveSettle(BillBook $book): void
    {
        $this->authoriseEdit();
        $this->resetErrorBag();

        if ($this->settleSource === '') {
            return;
        }

        try {
            $book->settle($this->ledgerId, $this->settleSource, $this->settleId, $this->amounts, $this->actor());
        } catch (ValidationException $e) {
            $this->setErrorBag($e->validator->errors());

            return;
        } catch (FieldRuleException $e) {
            $this->addError('amounts', $e->getMessage());

            return;
        }

        $this->dropSettle();
        $this->notice = 'Set against the bills. They show what is still due.';
    }

    public function dropSettle(): void
    {
        $this->settleSource = '';
        $this->settleId = 0;
        $this->amounts = [];
        $this->resetErrorBag();
    }

    // ---- undoing --------------------------------------------------------------------------------------------------

    public function askUndo(int $allocationId): void
    {
        $this->authoriseEdit();
        $this->resetErrorBag();
        $this->undoing = $allocationId;
        $this->undoReason = '';
        $this->dropSettle();
    }

    public function saveUndo(BillBook $book): void
    {
        $this->authoriseEdit();
        $this->resetErrorBag();

        if ($this->undoing === 0) {
            return;
        }

        try {
            $book->undo($this->undoing, $this->undoReason, $this->actor());
        } catch (ValidationException $e) {
            $this->setErrorBag($e->validator->errors());

            return;
        } catch (FieldRuleException $e) {
            $this->addError('reason', $e->getMessage());

            return;
        }

        $this->undoing = 0;
        $this->undoReason = '';
        $this->notice = 'Undone: the bill is due again and the money is back on account. The books do not change.';
    }

    public function dropUndo(): void
    {
        $this->undoing = 0;
        $this->undoReason = '';
        $this->resetErrorBag();
    }

    // ---- collection letter ----------------------------------------------------------------------------------------

    public function startLetter(): void
    {
        $this->authoriseRemind();
        $this->resetErrorBag();
        $this->writingLetter = true;
        $this->letterNote = '';
        $this->dropSettle();
        $this->undoing = 0;
    }

    public function sendLetter(CollectionLetters $letters): void
    {
        $this->authoriseRemind();
        $this->resetErrorBag();
        $this->validate(['letterNote' => ['nullable', 'string', 'max:1000']]);

        $ledger = Ledger::query()->findOrFail($this->ledgerId);

        try {
            $letter = $letters->email($ledger, $this->actor(), $this->letterNote);
        } catch (FieldRuleException $e) {
            $this->addError('letter', $e->getMessage());

            return;
        } catch (Throwable $e) {
            Log::warning('collection letter not sent', ['ledger' => $this->ledgerId, 'error' => $e->getMessage()]);
            $this->addError('letter', 'The e-mail could not be sent. Try again later, or download the letter and send it yourself.');

            return;
        }

        $this->writingLetter = false;
        $this->letterNote = '';
        $this->notice = 'The statement was e-mailed to '.$letter->sent_to.'.';
    }

    public function dropLetter(): void
    {
        $this->writingLetter = false;
        $this->letterNote = '';
        $this->resetErrorBag();
    }

    // ---- page -----------------------------------------------------------------------------------------------------

    public function render(Outstanding $figures, TenantContext $tenant): View
    {
        Gate::authorize('outstanding.side', $this->side);
        $ledger = Ledger::query()->findOrFail($this->ledgerId, ['id', 'company_id', 'code', 'name', 'ledger_type', 'email', 'credit_days', 'credit_limit']);
        $companyId = (int) $tenant->activeCompanyId();
        $reach = $tenant->accessibleLocationIdsFor($this->actor(), $companyId);
        $position = $figures->position($companyId, $this->ledgerId, $this->side, null, $reach);
        $canEdit = $this->actor()->can('outstanding.edit');

        return view('accounts.party-outstanding', [
            'ledger' => $ledger,
            'position' => $position,
            'openRows' => $this->openBills($figures, $tenant),
            'history' => $this->history($reach),
            'letters' => $this->side === Bill::RECEIVABLE
                ? CollectionLetter::query()->with('maker:id,name')->where('ledger_id', $this->ledgerId)->latest('id')->limit(10)->get()
                : collect(),
            'settling' => $this->settleSource === '' ? null : $this->moneyRow($figures, $tenant),
            'canEdit' => $canEdit,
            'canRemind' => $this->side === Bill::RECEIVABLE && $this->actor()->can('outstanding.remind'),
            'receivable' => $this->side === Bill::RECEIVABLE,
            'seesInvoices' => $this->actor()->can('sales_invoice.view'),
            'branchNames' => DB::table('locations')->where('company_id', $companyId)->pluck('name', 'id')->all(),
        ]);
    }

    /**
     * The party's open bills at the person's branches, with what may still go against each now (due less what waiting vouchers reserved).
     *
     * @return list<array{id: int, number: string, date: string, due: string, amount: string, settled: string, outstanding: string, available: string, days_overdue: int, location_id: int, invoice_id: int|null, origin: string}>
     */
    private function openBills(Outstanding $figures, TenantContext $tenant): array
    {
        $companyId = (int) $tenant->activeCompanyId();
        $reach = $tenant->accessibleLocationIdsFor($this->actor(), $companyId);
        $bills = $figures->bills($companyId, $this->side, now()->toDateString(), $reach, ['ledger_id' => $this->ledgerId])->get();
        $reserved = $figures->reserved($bills->pluck('id')->map(fn ($id) => (int) $id)->all());

        return $bills->map(function (stdClass $b) use ($reserved) {
            $free = bcsub((string) $b->outstanding, $reserved[(int) $b->id] ?? '0.00', 2);

            return [
                'id' => (int) $b->id, 'number' => (string) $b->bill_number, 'date' => (string) $b->bill_date, 'due' => (string) $b->due_date,
                'amount' => (string) $b->amount, 'settled' => (string) $b->settled, 'outstanding' => (string) $b->outstanding,
                'available' => bccomp($free, '0', 2) > 0 ? $free : '0.00', 'days_overdue' => (int) $b->days_overdue, 'location_id' => (int) $b->location_id,
                'invoice_id' => $b->sales_invoice_id !== null ? (int) $b->sales_invoice_id : null,
                'origin' => $b->sales_invoice_id !== null ? 'Sales invoice' : ((bool) $b->is_opening ? 'Opening bill' : 'Voucher'),
            ];
        })->values()->all();
    }

    /** The money being settled, if it is still the party's and has something on account at the person's branches. */
    private function moneyRow(Outstanding $figures, TenantContext $tenant): ?stdClass
    {
        $companyId = (int) $tenant->activeCompanyId();

        return $figures->money($companyId, $this->side, now()->toDateString(), $tenant->accessibleLocationIdsFor($this->actor(), $companyId), [$this->ledgerId])
            ->first(fn (stdClass $m) => $m->source === $this->settleSource && (int) $m->source_id === $this->settleId);
    }

    /**
     * What was set against the party's bills at the person's branches, newest first: what, against which bill, from which voucher or credit note, by whom.
     *
     * @param  list<int>|null  $reach
     * @return list<array<string, mixed>>
     */
    private function history(?array $reach): array
    {
        $rows = DB::table('bill_allocations as a')
            ->join('bills as b', 'b.id', '=', 'a.bill_id')
            ->leftJoin('voucher_lines as vl', 'vl.id', '=', 'a.voucher_line_id')
            ->leftJoin('vouchers as v', 'v.id', '=', 'vl.voucher_id')
            ->leftJoin('sales_returns as r', 'r.id', '=', 'a.sales_return_id')
            ->leftJoin('users as u', 'u.id', '=', 'a.created_by')
            ->where('b.ledger_id', $this->ledgerId)->where('b.side', $this->side)->where('a.company_id', (int) app(TenantContext::class)->activeCompanyId())
            ->when($reach !== null, fn ($q) => $q->whereIn('b.location_id', $reach === [] ? [0] : $reach))
            ->orderByDesc('a.id')->limit(60)
            ->get(['a.id', 'a.amount', 'a.kind', 'a.allocated_on', 'a.reason', 'a.undoes_id', 'a.created_at', 'b.bill_number', 'v.id as voucher_id', 'v.voucher_number',
                'r.id as return_id', 'r.return_number', 'u.name as by_name']);
        $undone = DB::table('bill_allocations')->whereIn('undoes_id', $rows->pluck('id')->all() === [] ? [0] : $rows->pluck('id')->all())->pluck('undoes_id')->map(fn ($id) => (int) $id)->all();

        return $rows->map(fn (stdClass $r) => [
            'id' => (int) $r->id, 'amount' => (string) $r->amount, 'kind' => (string) $r->kind, 'on' => (string) $r->allocated_on, 'reason' => $r->reason,
            'bill' => (string) $r->bill_number, 'voucher_id' => $r->voucher_id !== null ? (int) $r->voucher_id : null, 'voucher_number' => $r->voucher_number,
            'return_id' => $r->return_id !== null ? (int) $r->return_id : null, 'return_number' => $r->return_number, 'by' => $r->by_name,
            'undoable' => bccomp((string) $r->amount, '0', 2) > 0 && ! in_array((int) $r->id, $undone, true),
            'undone' => in_array((int) $r->id, $undone, true),
        ])->values()->all();
    }

    private function authoriseEdit(): void
    {
        if (! $this->actor()->can('outstanding.edit') || ! Gate::allows('outstanding.side', $this->side)) {
            throw new AuthorizationException;
        }
    }

    private function authoriseRemind(): void
    {
        if ($this->side !== Bill::RECEIVABLE || ! $this->actor()->can('outstanding.remind')) {
            throw new AuthorizationException;
        }
    }

    private function actor(): User
    {
        /** @var User $user */
        $user = Auth::user();

        return $user;
    }
}

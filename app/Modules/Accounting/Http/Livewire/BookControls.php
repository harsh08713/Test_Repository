<?php

namespace App\Modules\Accounting\Http\Livewire;

use App\Modules\Accounting\Services\BookLocks;
use App\Modules\Accounting\Services\FinancialYears;
use App\Modules\Accounting\Services\LedgerFreezes;
use App\Modules\CRM\Exceptions\FieldRuleException;
use App\Modules\Masters\Models\Ledger;
use App\Modules\Masters\Services\LedgerLookup;
use App\Modules\Shared\Models\Location;
use App\Modules\Shared\Tenancy\TenantContext;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * The controls of the books: the financial years (the first one is where the books begin), the book locks ("nothing dated on or before…", for the company or
 * a branch) and the frozen accounts. Seeing it is `financial_year.view`; opening a year `financial_year.create`; locks `books.lock`; freezes `ledger.freeze`.
 */
#[Title('Books and controls')]
class BookControls extends Component
{
    public string $firstStartsOn = '';

    public string $lockBranch = '';

    public string $lockThrough = '';

    public string $lockReason = '';

    public string $freezeSearch = '';

    #[Locked]
    public ?int $freezeLedgerId = null;

    public string $freezeReason = '';

    #[Locked]
    public string $notice = '';

    public function mount(): void
    {
        abort_unless(Auth::user()->can('financial_year.view'), 403);
    }

    public function openYear(FinancialYears $years): void
    {
        abort_unless(Auth::user()->can('financial_year.create'), 403);
        $this->resetErrorBag();

        try {
            $year = $years->open($this->companyId(), Auth::user(), $this->firstStartsOn === '' ? null : $this->firstStartsOn);
        } catch (FieldRuleException $e) {
            $this->addError('year', $e->getMessage());

            return;
        }

        $this->notice = "Financial year {$year->label} is open: vouchers may be dated from ".$year->starts_on->format('d-m-Y').' to '.$year->ends_on->format('d-m-Y').'.';
    }

    public function saveLock(BookLocks $locks): void
    {
        abort_unless(Auth::user()->can('books.lock'), 403);
        $this->resetErrorBag();

        try {
            $locks->set($this->companyId(), ctype_digit($this->lockBranch) ? (int) $this->lockBranch : null, $this->lockThrough === '' ? null : $this->lockThrough, $this->lockReason, Auth::user());
        } catch (ValidationException $e) {
            $this->setErrorBag($e->validator->errors());

            return;
        }

        $this->notice = $this->lockThrough === '' ? 'The lock is lifted.' : 'The books are locked up to '.date('d-m-Y', (int) strtotime($this->lockThrough)).'.';
        $this->reset('lockThrough', 'lockReason');
    }

    public function chooseLedger(int $id): void
    {
        abort_unless(Auth::user()->can('ledger.freeze'), 403);
        $this->freezeLedgerId = Ledger::query()->whereKey($id)->exists() ? $id : null;
        $this->freezeSearch = '';
    }

    public function freeze(LedgerFreezes $freezes, bool $frozen = true, ?int $ledgerId = null): void
    {
        abort_unless(Auth::user()->can('ledger.freeze'), 403);
        $this->resetErrorBag();
        $ledger = Ledger::query()->find($ledgerId ?? $this->freezeLedgerId);

        if ($ledger === null) {
            $this->addError('reason', 'Choose the account first.');

            return;
        }

        try {
            $freezes->set($ledger, $frozen, $this->freezeReason, Auth::user());
        } catch (ValidationException $e) {
            $this->setErrorBag($e->validator->errors());

            return;
        }

        $this->notice = $frozen ? "{$ledger->name} is frozen: nothing new may be posted to it." : "{$ledger->name} takes entries again.";
        $this->reset('freezeLedgerId', 'freezeReason');
    }

    public function render(FinancialYears $years, BookLocks $locks, LedgerFreezes $freezes, LedgerLookup $lookup): View
    {
        $companyId = $this->companyId();
        $all = $years->all($companyId);
        $user = Auth::user();

        return view('accounts.controls', [
            'years' => $all,
            'firstChoices' => $all->isEmpty() ? $years->firstChoices($companyId) : [],
            'next' => $all->isEmpty() ? null : $years->next($companyId),
            'canOpen' => $user->can('financial_year.create'),
            'canLock' => $user->can('books.lock'),
            'canFreeze' => $user->can('ledger.freeze'),
            'locks' => $locks->current($companyId),
            'lockHistory' => $locks->history($companyId, 15),
            'frozen' => $freezes->frozen($companyId),
            'branches' => Location::query()->orderBy('name')->pluck('name', 'id')->all(),
            'hits' => $user->can('ledger.freeze') && trim($this->freezeSearch) !== '' ? $lookup->search(null, $this->freezeSearch, 8) : collect(),
            'chosen' => $this->freezeLedgerId !== null ? Ledger::query()->find($this->freezeLedgerId, ['id', 'code', 'name']) : null,
        ]);
    }

    private function companyId(): int
    {
        return (int) app(TenantContext::class)->activeCompanyId();
    }
}

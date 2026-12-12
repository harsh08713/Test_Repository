<?php

namespace App\Modules\Accounting\Http\Livewire;

use App\Modules\Accounting\Models\Voucher;
use App\Modules\Accounting\Services\BillBook;
use App\Modules\Accounting\Services\SalesPosting;
use App\Modules\Accounting\Services\VoucherPoster;
use App\Modules\Accounting\Services\VoucherService;
use App\Modules\CRM\Exceptions\FieldRuleException;
use App\Modules\Sales\Models\SalesInvoice;
use App\Modules\Sales\Models\SalesReturn;
use App\Modules\Shared\Models\ActivityLog;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Attributes\Title;
use Livewire\Component;
use Throwable;

/** One voucher: its double entry, where it stands (draft → approval → posted, or cancelled / reversed), approval, cancelling a draft, reversing a posted one. */
#[Title('Voucher')]
class VoucherShow extends Component
{
    #[Locked]
    public int $voucherId = 0;

    /** '' | cancel | reverse */
    #[Locked]
    public string $asking = '';

    public string $reason = '';

    public string $reverseOn = '';

    #[Locked]
    public string $notice = '';

    public function mount(Voucher $voucher): void
    {
        Gate::authorize('view', $voucher);

        $this->voucherId = $voucher->id;
    }

    #[Computed]
    public function voucherModel(): Voucher
    {
        $voucher = Voucher::query()->with(['lines.ledger:id,code,name,ledger_type', 'lines.costCenter:id,name', 'lines.namedBills.bill:id,bill_number,ledger_id', 'location:id,name,code', 'headLedger:id,name',
            'financialYear:id,label', 'reverses:id,voucher_number', 'reversedBy:id,voucher_number', 'maker:id,name'])->findOrFail($this->voucherId);
        Gate::authorize('view', $voucher);

        return $voucher;
    }

    #[On('approval-changed')]
    public function refreshAfterApproval(): void
    {
        unset($this->voucherModel);
    }

    public function ask(string $what): void
    {
        if (in_array($what, ['cancel', 'reverse'], true)) {
            Gate::authorize($what, $this->voucherModel());
            $this->asking = $what;
            $this->reason = '';
            $this->reverseOn = now()->toDateString();
            $this->resetErrorBag();
        }
    }

    public function dismiss(): void
    {
        $this->asking = '';
        $this->resetErrorBag();
    }

    public function confirmAsked(VoucherService $service): void
    {
        $what = $this->asking;

        if (! in_array($what, ['cancel', 'reverse'], true)) {
            return;
        }

        $voucher = $this->voucherModel();
        Gate::authorize($what, $voucher);
        $this->resetErrorBag();

        try {
            if ($what === 'cancel') {
                $service->cancel($voucher, $this->reason, Auth::user());
                session()->flash('status', "Voucher {$voucher->voucher_number} is cancelled. It keeps its number and never reaches the books.");
                $this->redirectRoute('accounts.vouchers.show', $this->voucherId, navigate: false);

                return;
            }

            $reversal = $service->reverse($voucher, $this->reverseOn, $this->reason, Auth::user());
        } catch (ValidationException $e) {
            $this->setErrorBag($e->validator->errors());

            return;
        } catch (FieldRuleException $e) {
            $this->addError('workflow', $e->getMessage());
            $this->asking = '';

            return;
        }

        session()->flash('status', "Reversal {$reversal->voucher_number} is a draft with every line on the other side. Send it for approval: when it is posted, {$voucher->voucher_number} is marked reversed.");
        $this->redirectRoute('accounts.vouchers.show', $reversal, navigate: false);
    }

    /** Ask the poster again — after a book lock was lifted or an account thawed. */
    public function postNow(VoucherPoster $poster): void
    {
        $voucher = $this->voucherModel();
        Gate::authorize('post', $voucher);
        $this->resetErrorBag();

        try {
            $this->notice = $poster->post($voucher) ? 'Posted: the voucher is in the books.' : 'Nothing to do: the voucher was already posted.';
        } catch (Throwable) {
            $this->addError('workflow', 'It still cannot be posted: '.(string) Voucher::query()->whereKey($this->voucherId)->value('post_error'));
        }

        unset($this->voucherModel);
    }

    /**
     * Where an automatic voucher came from (A3a): what, its number, and a link for someone who may open it.
     *
     * @return array{what: string, number: string, url: string|null}|null
     */
    private function source(Voucher $voucher): ?array
    {
        if (! $voucher->isAutomatic() || $voucher->source_id === null) {
            return null;
        }

        $document = match ($voucher->source_type) {
            SalesPosting::INVOICE => SalesInvoice::query()->find($voucher->source_id),
            SalesPosting::RETURN => SalesReturn::query()->find($voucher->source_id),
            default => null,
        };

        return [
            'what' => match (true) {
                $document instanceof SalesInvoice => 'sales invoice',
                $document instanceof SalesReturn => $document->return_type === 'credit_note' ? 'credit note' : 'sales return',
                default => 'a document',
            },
            'number' => $document instanceof SalesInvoice ? (string) $document->invoice_number : ($document instanceof SalesReturn ? (string) $document->return_number : (string) $voucher->reference_no),
            'url' => match (true) {
                $document instanceof SalesInvoice && Gate::allows('view', $document) => route('sales.invoices.show', $document),
                $document instanceof SalesReturn && Gate::allows('view', $document) => route('sales.returns.show', $document),
                default => null,
            },
        ];
    }

    public function render(): View
    {
        $voucher = $this->voucherModel();

        $made = $voucher->posted_at !== null ? app(BillBook::class)->madeBy($voucher) : ['bills' => collect(), 'allocations' => collect()];

        return view('accounts.voucher-show', [
            'voucher' => $voucher,
            'madeBills' => $made['bills']->groupBy('voucher_line_id'),
            'madeAllocations' => $made['allocations']->groupBy('voucher_line_id'),
            'seesOutstanding' => Gate::allows('outstanding.list'),
            'source' => $this->source($voucher),
            'debit' => $voucher->lines->reduce(fn (string $c, $l) => bcadd($c, (string) $l->debit, 2), '0.00'),
            'credit' => $voucher->lines->reduce(fn (string $c, $l) => bcadd($c, (string) $l->credit, 2), '0.00'),
            'canEdit' => Gate::allows('update', $voucher),
            'canCancel' => Gate::allows('cancel', $voucher),
            'canReverse' => Gate::allows('reverse', $voucher),
            'canPost' => Gate::allows('post', $voucher),
            'pendingReversal' => Voucher::query()->where('reverses_voucher_id', $voucher->id)->whereNull('cancelled_at')->whereNull('posted_at')->first(['id', 'voucher_number']),
            'history' => Gate::allows('viewAudit', $voucher)
                ? ActivityLog::query()->with('causer')->where('subject_type', $voucher->getMorphClass())->where('subject_id', $voucher->id)->latest('id')->limit(30)->get()
                : collect(),
        ]);
    }
}

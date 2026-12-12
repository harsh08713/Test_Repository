<?php

namespace App\Modules\Procurement\Http\Livewire;

use App\Modules\CRM\Exceptions\FieldRuleException;
use App\Modules\Masters\Enums\LedgerType;
use App\Modules\Masters\Services\LedgerLookup;
use App\Modules\Procurement\Models\Rfq;
use App\Modules\Procurement\Models\RfqSupplier;
use App\Modules\Procurement\Services\RfqComparison;
use App\Modules\Procurement\Services\RfqService;
use App\Modules\Shared\Models\ActivityLog;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * One request for quotation: its lines, the suppliers asked and what each quoted, the comparison (RfqComparison) and the decision. Recording a quotation, a
 * refusal, asking one more supplier, sending, cancelling and awarding all go through RfqService, which checks everything again.
 */
#[Title('Request for quotation')]
class RfqShow extends Component
{
    #[Locked]
    public int $rfqId = 0;

    /** The rfq_suppliers row whose quotation is being typed in (0 = none). */
    #[Locked]
    public int $quoting = 0;

    /** @var array<string, mixed> */
    public array $quote = [];

    #[Locked]
    public int $declining = 0;

    public string $declineReason = '';

    #[Locked]
    public bool $cancelling = false;

    public string $cancelReason = '';

    public string $supplierSearch = '';

    /** @var array<int|string, string> rfq line id => rfq supplier id ('' = not now) */
    public array $choices = [];

    /** @var array<int|string, string> rfq line id => why the choice is not the lowest valid price */
    public array $reasons = [];

    public function mount(Rfq $rfq): void
    {
        Gate::authorize('view', $rfq);

        $this->rfqId = $rfq->id;
    }

    #[Computed]
    public function rfqModel(): Rfq
    {
        $rfq = Rfq::query()->with(['items.unit:id,code', 'location:id,name', 'requisition:id,requisition_number', 'maker:id,name'])->findOrFail($this->rfqId);
        Gate::authorize('view', $rfq);

        return $rfq;
    }

    public function sendRequest(RfqService $service): void
    {
        $rfq = $this->rfqModel();
        Gate::authorize('send', $rfq);

        if ($this->attempt(fn () => $service->send($rfq, Auth::user()))) {
            session()->flash('status', 'The request is with the suppliers. Download each one’s request below and record their quotations as they come in.');
            $this->redirectRoute('procurement.rfqs.show', $this->rfqId, navigate: false);
        }
    }

    public function inviteSupplier(int $ledgerId): void
    {
        $rfq = $this->rfqModel();
        Gate::authorize($rfq->isDraft() ? 'update' : 'quote', $rfq);

        if ($this->attempt(fn () => app(RfqService::class)->addSupplier($rfq, $ledgerId, Auth::user()))) {
            $this->supplierSearch = '';
            unset($this->rfqModel);
        }
    }

    public function startQuote(int $supplierId): void
    {
        $rfq = $this->rfqModel();
        Gate::authorize('quote', $rfq);
        $supplier = RfqSupplier::query()->where('rfq_id', $rfq->id)->whereKey($supplierId)->with('quoteLines')->firstOrFail();
        $existing = $supplier->quoteLines->keyBy('rfq_item_id');

        $this->quoting = (int) $supplier->id;
        $this->declining = 0;
        $this->resetErrorBag();
        $this->quote = [
            'quote_reference' => (string) $supplier->quote_reference, 'quote_date' => $supplier->quote_date?->toDateString() ?? now()->toDateString(),
            'valid_until' => (string) $supplier->valid_until?->toDateString(), 'payment_terms' => (string) $supplier->payment_terms, 'remarks' => (string) $supplier->remarks,
            'lines' => $rfq->items->mapWithKeys(fn ($l) => [(string) $l->id => [
                'rate' => $existing->has($l->id) ? rtrim(rtrim((string) $existing[$l->id]->rate, '0'), '.') : '',
                'lead_time_days' => $existing->has($l->id) && $existing[$l->id]->lead_time_days !== null ? (string) $existing[$l->id]->lead_time_days : '',
                'remarks' => $existing->has($l->id) ? (string) $existing[$l->id]->remarks : '',
            ]])->all(),
        ];
    }

    public function saveQuote(RfqService $service): void
    {
        $rfq = $this->rfqModel();
        Gate::authorize('quote', $rfq);

        if ($this->quoting > 0 && $this->attempt(fn () => $service->recordQuote($rfq, $this->quoting, $this->quote, Auth::user()), 'quote.')) {
            $this->quoting = 0;
            $this->quote = [];
            unset($this->rfqModel);
        }
    }

    public function startDecline(int $supplierId): void
    {
        $rfq = $this->rfqModel();
        Gate::authorize('quote', $rfq);
        RfqSupplier::query()->where('rfq_id', $rfq->id)->whereKey($supplierId)->firstOrFail();

        $this->declining = $supplierId;
        $this->quoting = 0;
        $this->declineReason = '';
        $this->resetErrorBag();
    }

    public function saveDecline(RfqService $service): void
    {
        $rfq = $this->rfqModel();
        Gate::authorize('quote', $rfq);

        if ($this->declining > 0 && $this->attempt(fn () => $service->decline($rfq, $this->declining, $this->declineReason, Auth::user()))) {
            $this->declining = 0;
            unset($this->rfqModel);
        }
    }

    public function askCancel(): void
    {
        Gate::authorize('cancel', $this->rfqModel());
        $this->cancelling = true;
        $this->cancelReason = '';
        $this->resetErrorBag();
    }

    public function confirmCancel(RfqService $service): void
    {
        $rfq = $this->rfqModel();
        Gate::authorize('cancel', $rfq);

        if ($this->attempt(fn () => $service->cancel($rfq, $this->cancelReason, Auth::user()))) {
            session()->flash('status', 'The request is cancelled.');
            $this->redirectRoute('procurement.rfqs.show', $this->rfqId, navigate: false);
        }
    }

    public function dismiss(): void
    {
        $this->quoting = 0;
        $this->declining = 0;
        $this->cancelling = false;
        $this->resetErrorBag();
    }

    /** Fill every line's choice with its lowest valid price (the first one asked, on a tie). */
    public function chooseLowest(RfqComparison $comparison): void
    {
        $rfq = $this->rfqModel();
        Gate::authorize('award', $rfq);

        foreach ($comparison->compare($rfq, withContext: false)['lines'] as $lineId => $line) {
            $this->choices[$lineId] = $line['lowest_suppliers'] === [] ? '' : (string) $line['lowest_suppliers'][0];
        }
    }

    public function awardAndOrder(RfqService $service): void
    {
        $rfq = $this->rfqModel();
        Gate::authorize('award', $rfq);
        $orders = [];

        if ($this->attempt(function () use ($service, $rfq, &$orders) {
            $orders = $service->award($rfq, $this->choices, $this->reasons, Auth::user());
        })) {
            $numbers = implode(', ', array_map(fn ($o) => $o->po_number, $orders));
            session()->flash('status', count($orders) === 1 ? "Purchase order {$numbers} made as a draft: check it and send it for approval." : "Purchase orders {$numbers} made as drafts: check them and send them for approval.");
            $this->redirectRoute('procurement.rfqs.show', $this->rfqId, navigate: false);
        }
    }

    /** Run a service call; a refusal goes to the form's errors (prefixed for a modal's fields) or the page's message. */
    private function attempt(callable $call, string $prefix = ''): bool
    {
        $this->resetErrorBag();

        try {
            $call();
        } catch (ValidationException $e) {
            foreach ($e->validator->errors()->messages() as $key => $messages) {
                $this->addError(in_array($key, ['award', 'choices', 'supplier', 'reason'], true) || str_starts_with($key, 'choices.') || str_starts_with($key, 'reasons.') ? $key : $prefix.$key, $messages[0]);
            }

            return false;
        } catch (FieldRuleException $e) {
            $this->addError('workflow', $e->getMessage());

            return false;
        }

        return true;
    }

    public function render(RfqComparison $comparison): View
    {
        $rfq = $this->rfqModel();
        $compared = $comparison->compare($rfq);
        $user = Auth::user();
        $canQuote = Gate::allows('quote', $rfq);
        $canInvite = $canQuote || Gate::allows('update', $rfq);

        $orders = $rfq->isAwarded() && $user->can('purchase_order.view')
            ? DB::table('rfq_suppliers as s')->join('purchase_orders as o', 'o.id', '=', 's.purchase_order_id')->where('s.rfq_id', $rfq->id)
                ->orderBy('o.id')->get(['o.id', 'o.po_number', 'o.supplier_name', 'o.total_amount', 'o.approval_status', 'o.state'])
            : collect();

        return view('procurement.rfq-show', [
            'rfq' => $rfq,
            'compared' => $compared,
            'quotedSuppliers' => array_filter($compared['suppliers'], fn (array $s) => $s['state'] === 'quoted'),
            'orders' => $orders,
            'canEdit' => Gate::allows('update', $rfq),
            'canSend' => Gate::allows('send', $rfq),
            'canQuote' => $canQuote,
            'canInvite' => $canInvite && count($compared['suppliers']) < Rfq::MAX_SUPPLIERS,
            'canAward' => Gate::allows('award', $rfq),
            'canCancel' => Gate::allows('cancel', $rfq),
            'supplierResults' => $canInvite && trim($this->supplierSearch) !== '' ? app(LedgerLookup::class)->search(LedgerType::Supplier, $this->supplierSearch, 6) : collect(),
            'quotingName' => $this->quoting > 0 ? ($compared['suppliers'][$this->quoting]['name'] ?? '') : '',
            'decliningName' => $this->declining > 0 ? ($compared['suppliers'][$this->declining]['name'] ?? '') : '',
            'history' => Gate::allows('viewAudit', $rfq)
                ? ActivityLog::query()->with('causer')->where('subject_type', $rfq->getMorphClass())->where('subject_id', $rfq->id)->latest('id')->limit(30)->get()
                : collect(),
        ]);
    }
}

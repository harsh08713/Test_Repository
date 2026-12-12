<?php

namespace App\Modules\Procurement\Http\Livewire;

use App\Modules\CRM\Exceptions\FieldRuleException;
use App\Modules\Procurement\Models\PurchaseRequisition;
use App\Modules\Procurement\Models\Rfq;
use App\Modules\Procurement\Services\PurchaseRequisitionService;
use App\Modules\Procurement\Services\RequisitionFigures;
use App\Modules\Shared\Models\ActivityLog;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Attributes\Title;
use Livewire\Component;

/** One requisition: its lines with what has been ordered and what is open, the orders that buy them, approval, closing and cancelling. */
#[Title('Purchase requisition')]
class PurchaseRequisitionShow extends Component
{
    #[Locked]
    public int $requisitionId = 0;

    /** '' | cancel | close */
    #[Locked]
    public string $ending = '';

    public string $reason = '';

    public function mount(PurchaseRequisition $purchaseRequisition): void
    {
        Gate::authorize('view', $purchaseRequisition);

        $this->requisitionId = $purchaseRequisition->id;
    }

    #[Computed]
    public function requisitionModel(): PurchaseRequisition
    {
        $requisition = PurchaseRequisition::query()->with(['items.unit:id,code,name', 'location:id,name,code', 'department:id,name', 'requester:id,name'])->findOrFail($this->requisitionId);
        Gate::authorize('view', $requisition);

        return $requisition;
    }

    #[On('approval-changed')]
    public function refreshAfterApproval(): void
    {
        unset($this->requisitionModel);
    }

    public function ask(string $what): void
    {
        if (in_array($what, ['cancel', 'close'], true)) {
            Gate::authorize($what, $this->requisitionModel());
            $this->ending = $what;
            $this->reason = '';
            $this->resetErrorBag();
        }
    }

    public function dismiss(): void
    {
        $this->ending = '';
        $this->resetErrorBag();
    }

    public function confirmEnding(PurchaseRequisitionService $service): void
    {
        $what = $this->ending;

        if (! in_array($what, ['cancel', 'close'], true)) {
            return;
        }

        $requisition = $this->requisitionModel();
        Gate::authorize($what, $requisition);
        $this->resetErrorBag();

        try {
            $what === 'cancel' ? $service->cancel($requisition, $this->reason, Auth::user()) : $service->close($requisition, $this->reason, Auth::user());
        } catch (ValidationException $e) {
            $this->setErrorBag($e->validator->errors());

            return;
        } catch (FieldRuleException $e) {
            $this->addError('workflow', $e->getMessage());
            $this->ending = '';

            return;
        }

        session()->flash('status', $what === 'cancel' ? 'The requisition is cancelled.' : 'The requisition is closed: nothing more will be ordered from it.');
        $this->redirectRoute('procurement.requisitions.show', $this->requisitionId, navigate: false);
    }

    public function render(RequisitionFigures $figures): View
    {
        $requisition = $this->requisitionModel();
        $lines = $figures->lines($requisition);

        $orders = ! Auth::user()->can('purchase_order.view') ? collect() : DB::table('purchase_order_items as oi')
            ->join('purchase_orders as o', 'o.id', '=', 'oi.purchase_order_id')
            ->whereIn('oi.purchase_requisition_item_id', $requisition->items->pluck('id')->all())->whereNull('oi.deleted_at')->whereNull('o.deleted_at')
            ->where('o.company_id', $requisition->company_id)->where('o.location_id', $requisition->location_id)
            ->groupBy('o.id', 'o.po_number', 'o.po_date', 'o.supplier_name', 'o.approval_status', 'o.state')
            ->orderByDesc('o.id')
            ->get(['o.id', 'o.po_number', 'o.po_date', 'o.supplier_name', 'o.approval_status', 'o.state']);

        return view('procurement.requisition-show', [
            'requisition' => $requisition,
            'figures' => $lines,
            'anyOpen' => collect($lines)->contains(fn (array $l) => bccomp($l['open'], '0', 3) > 0),
            'orders' => $orders,
            'canEdit' => Gate::allows('update', $requisition) && $requisition->isOpen(),
            'canCancel' => Gate::allows('cancel', $requisition),
            'canClose' => Gate::allows('close', $requisition),
            'canOrder' => Gate::allows('order', $requisition),
            'canAskPrices' => $requisition->isOrderable() && Gate::allows('create', Rfq::class),
            'history' => Gate::allows('viewAudit', $requisition)
                ? ActivityLog::query()->with('causer')->where('subject_type', $requisition->getMorphClass())->where('subject_id', $requisition->id)->latest('id')->limit(30)->get()
                : collect(),
        ]);
    }
}

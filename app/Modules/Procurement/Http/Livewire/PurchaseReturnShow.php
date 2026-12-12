<?php

namespace App\Modules\Procurement\Http\Livewire;

use App\Modules\Procurement\Models\PurchaseReturn;
use App\Modules\Procurement\Services\PurchaseReturnPoster;
use App\Modules\Shared\Models\ActivityLog;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Attributes\Title;
use Livewire\Component;
use Throwable;

/** One purchase return: what goes back, from stock or rejected at the receipt, its value, whether the goods have left stock, the debit note and the approval panel. */
#[Title('Purchase return')]
class PurchaseReturnShow extends Component
{
    #[Locked]
    public int $returnId = 0;

    public function mount(PurchaseReturn $purchaseReturn): void
    {
        Gate::authorize('view', $purchaseReturn);

        $this->returnId = $purchaseReturn->id;
    }

    #[Computed]
    public function returnModel(): PurchaseReturn
    {
        $return = PurchaseReturn::query()->with(['grn', 'location:id,name,code', 'items.unit:id,code,name'])->findOrFail($this->returnId);
        Gate::authorize('view', $return);

        return $return;
    }

    #[On('approval-changed')]
    public function refreshAfterApproval(): void
    {
        unset($this->returnModel);
    }

    /** Take the goods of an approved return out of stock now, when it failed at the time. Asking twice is harmless: it is posted once. */
    public function postNow(PurchaseReturnPoster $poster): void
    {
        $return = $this->returnModel();
        Gate::authorize('approve', $return);

        try {
            $poster->post($return);
        } catch (Throwable) {
            unset($this->returnModel);
            $this->addError('workflow', 'The goods could not be taken out of stock just now; the reason is shown on the page and it will be tried again automatically.');

            return;
        }

        unset($this->returnModel);
        session()->flash('status', 'The goods are out of stock.');
    }

    public function render(): View
    {
        $return = $this->returnModel();

        return view('procurement.return-show', [
            'return' => $return,
            'canViewGrn' => $return->grn !== null && Gate::allows('view', $return->grn),
            'canEdit' => Gate::allows('update', $return),
            'canPost' => $return->isApproved() && $return->posted_at === null && Gate::allows('approve', $return),
            'history' => Gate::allows('viewAudit', $return)
                ? ActivityLog::query()->with('causer')->where('subject_type', $return->getMorphClass())->where('subject_id', $return->id)->latest('id')->limit(30)->get()
                : collect(),
        ]);
    }
}

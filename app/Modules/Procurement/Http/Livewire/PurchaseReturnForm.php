<?php

namespace App\Modules\Procurement\Http\Livewire;

use App\Models\User;
use App\Modules\CRM\Exceptions\FieldRuleException;
use App\Modules\Procurement\Models\Grn;
use App\Modules\Procurement\Models\GrnItem;
use App\Modules\Procurement\Models\PurchaseReturn;
use App\Modules\Procurement\Services\PurchaseReturnService;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * Make (or change a draft of) a purchase return against one goods receipt: why, when, and how much of each line goes back — of what was accepted (out of stock)
 * and of what was rejected at the receipt. The figures shown are PurchaseReturnService::preview, the same arithmetic the save uses; only the typed quantities are
 * taken from the browser.
 */
#[Title('Purchase return')]
class PurchaseReturnForm extends Component
{
    #[Locked]
    public int $grnId = 0;

    #[Locked]
    public ?int $returnId = null;

    public string $returnDate = '';

    public string $reason = '';

    public string $vehicleNo = '';

    /** @var array<string, array<int|string, string>> ['accepted' => [receipt line id => quantity], 'rejected' => [...]] */
    public array $quantities = ['accepted' => [], 'rejected' => []];

    public function mount(?int $grn = null, ?int $editing = null): void
    {
        $this->returnDate = now()->toDateString();

        if ($editing !== null) {
            $return = PurchaseReturn::query()->with('items')->findOrFail($editing);
            Gate::authorize('update', $return);

            $this->returnId = $return->id;
            $this->grnId = $return->grn_id;
            $this->returnDate = $return->return_date->toDateString();
            $this->reason = $return->reason;
            $this->vehicleNo = (string) $return->vehicle_no;

            foreach ($return->items as $line) {
                $this->quantities[$line->kind][$line->grn_item_id] = rtrim(rtrim((string) $line->quantity, '0'), '.');
            }

            return;
        }

        $receipt = Grn::query()->findOrFail((int) $grn);
        Gate::authorize('makeFor', [PurchaseReturn::class, $receipt]);
        $this->grnId = $receipt->id;
    }

    public function save(PurchaseReturnService $service): void
    {
        $this->resetErrorBag();
        $grn = Grn::query()->findOrFail($this->grnId);
        $input = ['return_date' => $this->returnDate, 'reason' => $this->reason, 'vehicle_no' => $this->vehicleNo, 'lines' => $this->quantities];

        try {
            if ($this->returnId !== null) {
                $return = PurchaseReturn::query()->findOrFail($this->returnId);
                Gate::authorize('update', $return);
                $return = $service->update($return, $input, $this->actor());
            } else {
                Gate::authorize('makeFor', [PurchaseReturn::class, $grn]);
                $return = $service->create($grn, $input, $this->actor());
            }
        } catch (ValidationException $e) {
            $this->setErrorBag($e->validator->errors());

            return;
        } catch (FieldRuleException $e) {
            $this->addError('form', $e->getMessage());

            return;
        }

        session()->flash('status', $this->returnId !== null ? 'Saved.' : "Purchase return {$return->return_number} saved as a draft. Send it for approval when it is ready.");
        $this->redirectRoute('procurement.returns.show', $return, navigate: false);
    }

    public function render(PurchaseReturnService $service): View
    {
        $grn = Grn::query()->findOrFail($this->grnId);

        return view('procurement.return-form', [
            'grn' => $grn,
            'lines' => GrnItem::query()->with('unit:id,code,name')->where('grn_id', $grn->id)->orderBy('line_no')->get(),
            'left' => $service->returnable($grn, $this->returnId),
            'preview' => $service->preview($grn, $this->quantities, $this->returnId),
            'editing' => $this->returnId !== null,
            'today' => now()->toDateString(),
        ]);
    }

    private function actor(): User
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 403);

        return $user;
    }
}

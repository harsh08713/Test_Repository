<?php

namespace App\Modules\InstalledBase\Http\Livewire;

use App\Modules\CRM\Exceptions\FieldRuleException;
use App\Modules\InstalledBase\Models\InstalledMachine;
use App\Modules\InstalledBase\Models\UpgradeOffer;
use App\Modules\InstalledBase\Models\UpgradeOfferBuyback;
use App\Modules\InstalledBase\Services\BuybackValuer;
use App\Modules\InstalledBase\Services\InstalledBaseService;
use App\Modules\Shared\Models\ActivityLog;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

/** One machine at a customer's site: what and where, its cover, what it would fetch as a buyback today, the offers it has been on, and its state. */
#[Title('Installed machine')]
class MachineShow extends Component
{
    #[Locked]
    public int $machineId = 0;

    /** '' | not_working | in_use | replaced | scrapped */
    #[Locked]
    public string $changing = '';

    public string $note = '';

    public string $onDate = '';

    public function mount(InstalledMachine $machine): void
    {
        Gate::authorize('view', $machine);
        $this->machineId = $machine->id;
    }

    private function machineModel(): InstalledMachine
    {
        $machine = InstalledMachine::query()->with(['customer:id,name', 'location:id,name', 'item:id,code,name'])->findOrFail($this->machineId);
        Gate::authorize('view', $machine);

        return $machine;
    }

    public function startChange(string $state): void
    {
        Gate::authorize('update', $this->machineModel());

        if (in_array($state, ['in_use', 'not_working', 'replaced', 'scrapped'], true)) {
            $this->changing = $state;
            $this->note = '';
            $this->onDate = now()->toDateString();
            $this->resetErrorBag();
        }
    }

    public function confirmChange(InstalledBaseService $service): void
    {
        $machine = $this->machineModel();
        Gate::authorize('update', $machine);
        $this->resetErrorBag();

        try {
            $service->setState($machine, $this->changing, $this->note, $this->onDate, Auth::user());
        } catch (ValidationException $e) {
            $this->setErrorBag($e->validator->errors());

            return;
        } catch (FieldRuleException $e) {
            $this->addError('form', $e->getMessage());
            $this->changing = '';

            return;
        }

        session()->flash('status', 'The machine is now “'.(InstalledMachine::STATES[$this->changing] ?? $this->changing).'”.');
        $this->redirectRoute('installed-base.machines.show', $this->machineId, navigate: false);
    }

    public function dismiss(): void
    {
        $this->changing = '';
        $this->resetErrorBag();
    }

    public function render(BuybackValuer $valuer): View
    {
        $machine = $this->machineModel();
        $offerIds = UpgradeOfferBuyback::query()->where('installed_machine_id', $machine->id)->pluck('upgrade_offer_id');

        return view('installed-base.machine-show', [
            'machine' => $machine,
            'valuation' => $machine->inService() ? [
                'b' => $valuer->suggest($machine, 'b', now(), (int) $machine->location_id),
                'dead' => $valuer->suggest($machine, 'dead', now(), (int) $machine->location_id),
            ] : null,
            'offers' => UpgradeOffer::query()->whereIn('id', $offerIds)->orderByDesc('id')->get(['id', 'offer_number', 'offer_date', 'stage', 'approval_status', 'buyback_total', 'company_id', 'location_id']),
            'canEdit' => Gate::allows('update', $machine),
            'canOffer' => $machine->inService() && Gate::allows('create', UpgradeOffer::class),
            'history' => ActivityLog::query()->with('causer')->where('subject_type', $machine->getMorphClass())->where('subject_id', $machine->id)->latest('id')->limit(30)->get(),
        ]);
    }
}

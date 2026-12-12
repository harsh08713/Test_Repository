<?php

namespace App\Modules\InstalledBase\Http\Livewire;

use App\Modules\CRM\Exceptions\FieldRuleException;
use App\Modules\InstalledBase\Models\InstalledMachine;
use App\Modules\InstalledBase\Services\InstalledBaseService;
use App\Modules\Masters\Enums\LedgerType;
use App\Modules\Masters\Services\ItemLookup;
use App\Modules\Masters\Services\LedgerLookup;
use App\Modules\Shared\Models\Location;
use App\Modules\Shared\Tenancy\TenantContext;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

/** Record a machine at a customer's site, or correct one; InstalledBaseService checks every value again whatever was sent. */
#[Title('Installed machine')]
class MachineForm extends Component
{
    #[Locked]
    public ?int $machineId = null;

    public string $locationId = '';

    public string $customerId = '';

    public string $customerLabel = '';

    public string $customerSearch = '';

    public string $itemId = '';

    public string $itemLabel = '';

    public string $itemSearch = '';

    public string $description = '';

    public string $make = '';

    public string $modelName = '';

    public string $serialNo = '';

    public bool $suppliedByUs = false;

    public string $department = '';

    public string $installedOn = '';

    public string $purchaseValue = '';

    public string $warrantyUntil = '';

    public string $coverKind = 'none';

    public string $coverUntil = '';

    public string $remarks = '';

    public function mount(?int $editing = null): void
    {
        if ($editing !== null) {
            $m = InstalledMachine::query()->with(['customer:id,name', 'item:id,code,name'])->findOrFail($editing);
            Gate::authorize('update', $m);

            $this->machineId = $m->id;
            $this->locationId = (string) $m->location_id;
            $this->customerId = (string) $m->customer_ledger_id;
            $this->customerLabel = (string) $m->customer?->name;
            $this->itemId = (string) $m->item_id;
            $this->itemLabel = $m->item ? trim($m->item->code.' · '.$m->item->name) : '';
            $this->description = $m->description;
            $this->make = (string) $m->make;
            $this->modelName = (string) $m->model;
            $this->serialNo = (string) $m->serial_no;
            $this->suppliedByUs = $m->supplied_by_us;
            $this->department = (string) $m->department;
            $this->installedOn = $m->installed_on->toDateString();
            $this->purchaseValue = $m->purchase_value === null ? '' : (string) $m->purchase_value;
            $this->warrantyUntil = (string) $m->warranty_until?->toDateString();
            $this->coverKind = $m->cover_kind;
            $this->coverUntil = (string) $m->cover_until?->toDateString();
            $this->remarks = (string) $m->remarks;

            return;
        }

        Gate::authorize('create', InstalledMachine::class);
        $this->locationId = (string) (app(TenantContext::class)->activeLocationId() ?? '');

        $customer = (string) request()->query('customer', '');

        if (ctype_digit($customer)) {
            $this->pickCustomer((int) $customer);
        }
    }

    public function pickCustomer(int $id): void
    {
        $ledger = app(LedgerLookup::class)->usable($id, LedgerType::Customer);

        if ($ledger !== null) {
            $this->customerId = (string) $ledger->id;
            $this->customerLabel = $ledger->name;
            $this->customerSearch = '';
        }
    }

    public function clearCustomer(): void
    {
        $this->customerId = '';
        $this->customerLabel = '';
    }

    public function pickItem(int $id): void
    {
        $item = app(ItemLookup::class)->usable($id);

        if ($item !== null) {
            $this->itemId = (string) $item->id;
            $this->itemLabel = trim($item->code.' · '.$item->name);
            $this->itemSearch = '';
            $this->suppliedByUs = true;
            $this->description = $this->description === '' ? $item->name : $this->description;
        }
    }

    public function clearItem(): void
    {
        $this->itemId = '';
        $this->itemLabel = '';
    }

    public function save(InstalledBaseService $service): void
    {
        $this->resetErrorBag();

        $input = [
            'location_id' => $this->locationId, 'customer_ledger_id' => $this->customerId, 'item_id' => $this->itemId, 'description' => $this->description, 'make' => $this->make,
            'model' => $this->modelName, 'serial_no' => $this->serialNo, 'supplied_by_us' => $this->suppliedByUs, 'department' => $this->department, 'installed_on' => $this->installedOn,
            'purchase_value' => $this->purchaseValue, 'warranty_until' => $this->warrantyUntil, 'cover_kind' => $this->coverKind, 'cover_until' => $this->coverUntil, 'remarks' => $this->remarks,
        ];

        try {
            if ($this->machineId !== null) {
                $machine = InstalledMachine::query()->findOrFail($this->machineId);
                Gate::authorize('update', $machine);
                $machine = $service->save($machine, $input, Auth::user());
            } else {
                Gate::authorize('create', InstalledMachine::class);
                $machine = $service->save(null, $input, Auth::user());
            }
        } catch (ValidationException $e) {
            $this->setErrorBag($e->validator->errors());

            return;
        } catch (FieldRuleException $e) {
            $this->addError('form', $e->getMessage());

            return;
        }

        session()->flash('status', 'The machine is recorded.');
        $this->redirectRoute('installed-base.machines.show', $machine, navigate: false);
    }

    public function render(): View
    {
        return view('installed-base.machine-form', [
            'branches' => Location::query()->where('status', 'active')->orderBy('name')->pluck('name', 'id')->all(),
            'customers' => trim($this->customerSearch) === '' ? [] : app(LedgerLookup::class)->search(LedgerType::Customer, $this->customerSearch, 8)->map(fn ($l) => ['id' => $l->id, 'name' => $l->name])->all(),
            'items' => trim($this->itemSearch) === '' ? [] : app(ItemLookup::class)->search($this->itemSearch, 6)->map(fn ($i) => ['id' => $i->id, 'label' => trim($i->code.' · '.$i->name)])->all(),
            'editing' => $this->machineId !== null,
            'coverKinds' => InstalledMachine::COVER_KINDS,
        ]);
    }
}

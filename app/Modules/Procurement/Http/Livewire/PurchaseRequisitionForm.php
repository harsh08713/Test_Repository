<?php

namespace App\Modules\Procurement\Http\Livewire;

use App\Modules\CRM\Exceptions\FieldRuleException;
use App\Modules\Masters\Models\Department;
use App\Modules\Masters\Services\ItemLookup;
use App\Modules\Procurement\Models\PurchaseRequisition;
use App\Modules\Procurement\Services\PurchaseRequisitionService;
use App\Modules\Shared\Models\Location;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * Raise (or change a draft of) a purchase requisition. The lines may be started from the reorder list or the material plan of the chosen branch;
 * PurchaseRequisitionService checks every value again whatever was sent.
 */
#[Title('Purchase requisition')]
class PurchaseRequisitionForm extends Component
{
    #[Locked]
    public ?int $requisitionId = null;

    public string $locationId = '';

    public string $departmentId = '';

    public string $neededBy = '';

    public string $priority = 'normal';

    public string $purpose = '';

    public string $remarks = '';

    #[Locked]
    public string $source = 'manual';

    /** @var list<array<string, string>> */
    public array $rows = [];

    public function mount(?int $editing = null): void
    {
        $this->neededBy = now()->addWeek()->toDateString();

        if ($editing !== null) {
            $requisition = PurchaseRequisition::query()->with('items')->findOrFail($editing);
            Gate::authorize('update', $requisition);

            $this->requisitionId = $requisition->id;
            $this->locationId = (string) $requisition->location_id;
            $this->departmentId = (string) $requisition->department_id;
            $this->neededBy = $requisition->needed_by->toDateString();
            $this->priority = $requisition->priority;
            $this->purpose = $requisition->purpose;
            $this->remarks = (string) $requisition->remarks;
            $this->source = $requisition->source;
            $this->rows = $requisition->items->map(fn ($l) => [
                'key' => Str::random(6), 'item_id' => (string) $l->item_id, 'item_label' => $l->item_name, 'search' => '', 'unit_id' => (string) $l->unit_id,
                'quantity' => rtrim(rtrim((string) $l->quantity, '0'), '.'), 'notes' => (string) $l->notes,
            ])->all();

            return;
        }

        Gate::authorize('create', PurchaseRequisition::class);
        $this->rows = [$this->blank()];

        // the reorder list and the material plan link here with the branch they were looking at
        $from = (string) request()->query('from', '');
        $branch = (string) request()->query('branch', '');

        if (ctype_digit($branch) && Location::query()->whereKey((int) $branch)->exists()) {
            $this->locationId = $branch;

            if (in_array($from, ['reorder', 'plan'], true)) {
                $this->fillFrom($from);
            }
        }
    }

    /** @return array<string, string> */
    private function blank(): array
    {
        return ['key' => Str::random(6), 'item_id' => '', 'item_label' => '', 'search' => '', 'unit_id' => '', 'quantity' => '', 'notes' => ''];
    }

    public function suggest(string $from): void
    {
        $this->resetErrorBag();

        if (! in_array($from, ['reorder', 'plan'], true) || $this->requisitionId !== null) {
            return;
        }

        if (! ctype_digit($this->locationId)) {
            $this->addError('location_id', 'Choose the branch first.');

            return;
        }

        $this->fillFrom($from);
    }

    private function fillFrom(string $from): void
    {
        Gate::authorize('create', PurchaseRequisition::class);
        $suggested = app(PurchaseRequisitionService::class)->suggest($from, (int) $this->locationId, Auth::user());

        if ($suggested === []) {
            $this->addError('form', 'Nothing to ask for from there: there is no shortage that is not already on a requisition.');

            return;
        }

        $this->source = $from;
        $this->rows = array_map(fn (array $r) => ['key' => Str::random(6), 'search' => '', 'notes' => ''] + $r, $suggested);
    }

    public function addRow(): void
    {
        if (count($this->rows) < PurchaseRequisitionService::MAX_LINES) {
            $this->rows[] = $this->blank();
        }
    }

    public function removeRow(int $index): void
    {
        unset($this->rows[$index]);
        $this->rows = array_values($this->rows) ?: [$this->blank()];
    }

    public function pickItem(int $index, int $id): void
    {
        $item = app(ItemLookup::class)->usable($id);

        if ($item !== null && isset($this->rows[$index])) {
            $this->rows[$index] = [...$this->rows[$index], 'item_id' => (string) $item->id, 'item_label' => trim($item->code.' · '.$item->name), 'unit_id' => (string) $item->base_unit_id, 'search' => ''];
        }
    }

    public function clearItem(int $index): void
    {
        if (isset($this->rows[$index])) {
            $this->rows[$index] = [...$this->rows[$index], 'item_id' => '', 'item_label' => '', 'unit_id' => '', 'search' => ''];
        }
    }

    public function save(PurchaseRequisitionService $service): void
    {
        $this->resetErrorBag();

        $input = [
            'location_id' => $this->locationId, 'department_id' => $this->departmentId, 'needed_by' => $this->neededBy, 'priority' => $this->priority,
            'purpose' => $this->purpose, 'remarks' => $this->remarks, 'source' => $this->source, 'items' => $this->rows,
        ];

        try {
            if ($this->requisitionId !== null) {
                $requisition = PurchaseRequisition::query()->findOrFail($this->requisitionId);
                Gate::authorize('update', $requisition);
                $requisition = $service->update($requisition, $input, Auth::user());
            } else {
                Gate::authorize('create', PurchaseRequisition::class);
                $requisition = $service->create($input, Auth::user());
            }
        } catch (ValidationException $e) {
            $this->setErrorBag($e->validator->errors());

            return;
        } catch (FieldRuleException $e) {
            $this->addError('form', $e->getMessage());

            return;
        }

        session()->flash('status', "Requisition {$requisition->requisition_number} saved. Send it for approval when it is ready.");
        $this->redirectRoute('procurement.requisitions.show', $requisition, navigate: false);
    }

    public function render(): View
    {
        $lookup = app(ItemLookup::class);
        $itemUnits = [];
        $results = [];

        foreach ($this->rows as $i => $row) {
            if (ctype_digit($row['item_id'] ?? '') && ($item = $lookup->usable((int) $row['item_id'])) !== null) {
                $itemUnits[$i] = collect([$item->baseUnit, ...$item->uoms->map->unit])->filter()->unique('id')->mapWithKeys(fn ($u) => [$u->id => "{$u->name} ({$u->code})"])->all();
            }

            if (trim($row['search'] ?? '') !== '') {
                $results[$i] = $lookup->search($row['search'], 6)->map(fn ($h) => ['id' => $h->id, 'label' => trim($h->code.' · '.$h->name)])->all();
            }
        }

        return view('procurement.requisition-form', [
            'branches' => Location::query()->where('status', 'active')->orderBy('name')->pluck('name', 'id')->all(),
            'departments' => Department::query()->where('status', 'active')->orderBy('name')->pluck('name', 'id')->all(),
            'itemUnits' => $itemUnits,
            'results' => $results,
            'editing' => $this->requisitionId !== null,
            'max' => PurchaseRequisitionService::MAX_LINES,
        ]);
    }
}

<?php

namespace App\Modules\Procurement\Http\Livewire;

use App\Modules\CRM\Exceptions\FieldRuleException;
use App\Modules\Masters\Enums\LedgerType;
use App\Modules\Masters\Exceptions\UomException;
use App\Modules\Masters\Services\ItemLookup;
use App\Modules\Masters\Services\LedgerLookup;
use App\Modules\Masters\Services\UomConverter;
use App\Modules\Procurement\Models\PurchaseOrder;
use App\Modules\Procurement\Models\PurchaseRequisition;
use App\Modules\Procurement\Services\PurchaseOrderService;
use App\Modules\Procurement\Services\RequisitionFigures;
use App\Modules\Shared\Models\Location;
use App\Modules\Shared\Tenancy\TenantContext;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * Make (or change a draft of) a purchase order: the supplier, the branch it is for, and the items with their units, quantities and rates. Only an
 * approved, active supplier and approved, active items can be picked; PurchaseOrderService checks every value again whatever was sent.
 */
#[Title('Purchase order')]
class PurchaseOrderForm extends Component
{
    #[Locked]
    public ?int $orderId = null;

    public string $locationId = '';

    public string $supplierId = '';

    public string $supplierLabel = '';

    public string $supplierSearch = '';

    public string $poDate = '';

    public string $expectedDate = '';

    public string $terms = '';

    public string $remarks = '';

    /** @var list<array<string, string>> */
    public array $rows = [];

    public function mount(?int $editing = null): void
    {
        $this->poDate = now()->toDateString();

        if ($editing !== null) {
            $order = PurchaseOrder::query()->with(['items', 'supplier:id,code,name'])->findOrFail($editing);
            Gate::authorize('update', $order);

            $this->orderId = $order->id;
            $this->locationId = (string) $order->location_id;
            $this->supplierId = (string) $order->supplier_ledger_id;
            $this->supplierLabel = trim($order->supplier?->code.' · '.$order->supplier_name);
            $this->poDate = $order->po_date->toDateString();
            $this->expectedDate = $order->expected_date->toDateString();
            $this->terms = (string) $order->terms;
            $this->remarks = (string) $order->remarks;
            $this->rows = $order->items->map(fn ($l) => [
                'key' => Str::random(6), 'item_id' => (string) $l->item_id, 'item_label' => $l->item_name, 'search' => '', 'unit_id' => (string) $l->unit_id,
                'quantity' => rtrim(rtrim((string) $l->quantity, '0'), '.'), 'rate' => rtrim(rtrim((string) $l->rate, '0'), '.'),
                'requisition_item_id' => (string) $l->purchase_requisition_item_id,
            ])->all();

            return;
        }

        Gate::authorize('create', PurchaseOrder::class);
        $this->rows = [$this->blank()];

        if (ctype_digit($from = (string) request()->query('requisition', ''))) {
            $this->startFrom((int) $from);
        }
    }

    /** "Order these items" on a requisition: its branch and every line still open; the supplier and the rates are the buyer's. */
    private function startFrom(int $requisitionId): void
    {
        $requisition = PurchaseRequisition::query()->findOrFail($requisitionId);
        Gate::authorize('order', $requisition);

        $rows = [];

        foreach ($this->openRequisitionLines((int) $requisition->location_id) as $line) {
            if ($line['requisition_id'] === (int) $requisition->id && ($row = $this->rowFor($line)) !== null) {
                $rows[] = $row;
            }
        }

        if ($rows !== []) {
            $this->locationId = (string) $requisition->location_id;
            $this->rows = $rows;
        }
    }

    /** @return list<array<string, mixed>> */
    private function openRequisitionLines(int $locationId): array
    {
        return app(RequisitionFigures::class)->openLines((int) app(TenantContext::class)->activeCompanyId(), [$locationId]);
    }

    /**
     * @param  array<string, mixed>  $line  an open requisition line
     * @return array<string, string>|null
     */
    private function rowFor(array $line): ?array
    {
        $item = app(ItemLookup::class)->usable((int) $line['item_id']);

        if ($item === null) {
            return null;
        }

        $unit = (int) $line['unit_id'] === (int) $item->base_unit_id ? $item->baseUnit : $item->uoms->firstWhere('unit_id', (int) $line['unit_id'])?->unit;
        $quantity = (string) $line['open'];
        $unitId = (int) $item->base_unit_id;

        if ($unit !== null) {
            try {
                $quantity = app(UomConverter::class)->fromBase($item, $quantity, $unit);
                $unitId = (int) $unit->getKey();
            } catch (UomException) {
                // what is left is not a whole number of that unit: order it in the base unit
            }
        }

        return [
            ...$this->blank(), 'item_id' => (string) $item->id, 'item_label' => trim($item->code.' · '.$item->name), 'unit_id' => (string) $unitId,
            'quantity' => rtrim(rtrim($quantity, '0'), '.'), 'requisition_item_id' => (string) $line['id'],
        ];
    }

    public function addRequisitionLine(int $lineId): void
    {
        if (! ctype_digit($this->locationId) || ! Auth::user()->can('purchase_requisition.view')
            || collect($this->rows)->contains(fn (array $r) => ($r['requisition_item_id'] ?? '') === (string) $lineId)
            || ! Location::query()->whereKey((int) $this->locationId)->exists()) {
            return;
        }

        $line = collect($this->openRequisitionLines((int) $this->locationId))->firstWhere('id', $lineId);

        if ($line !== null && ($row = $this->rowFor($line)) !== null) {
            if (count($this->rows) === 1 && ($this->rows[0]['item_id'] ?? '') === '') {
                $this->rows = [$row];
            } elseif (count($this->rows) < PurchaseOrderService::MAX_LINES) {
                $this->rows[] = $row;
            }
        }
    }

    public function unlinkRequisition(int $index): void
    {
        if (isset($this->rows[$index])) {
            $this->rows[$index]['requisition_item_id'] = '';
        }
    }

    /** @return array<string, string> */
    private function blank(): array
    {
        return ['key' => Str::random(6), 'item_id' => '', 'item_label' => '', 'search' => '', 'unit_id' => '', 'quantity' => '', 'rate' => '', 'requisition_item_id' => ''];
    }

    public function addRow(): void
    {
        if (count($this->rows) < PurchaseOrderService::MAX_LINES) {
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
            $this->rows[$index] = [...$this->rows[$index], 'item_id' => '', 'item_label' => '', 'unit_id' => '', 'search' => '', 'requisition_item_id' => ''];
        }
    }

    public function pickSupplier(int $id): void
    {
        $supplier = app(LedgerLookup::class)->usable($id, LedgerType::Supplier);

        if ($supplier !== null) {
            $this->supplierId = (string) $supplier->id;
            $this->supplierLabel = trim($supplier->code.' · '.$supplier->name);
            $this->supplierSearch = '';
        }
    }

    public function clearSupplier(): void
    {
        $this->supplierId = $this->supplierLabel = '';
    }

    public function save(PurchaseOrderService $service): void
    {
        $this->resetErrorBag();

        $input = [
            'location_id' => $this->locationId, 'supplier_ledger_id' => $this->supplierId, 'po_date' => $this->poDate, 'expected_date' => $this->expectedDate,
            'terms' => $this->terms, 'remarks' => $this->remarks, 'items' => $this->rows,
        ];

        try {
            if ($this->orderId !== null) {
                $order = PurchaseOrder::query()->findOrFail($this->orderId);
                Gate::authorize('update', $order);
                $order = $service->update($order, $input, Auth::user());
            } else {
                Gate::authorize('create', PurchaseOrder::class);
                $order = $service->create($input, Auth::user());
            }
        } catch (ValidationException $e) {
            $this->setErrorBag($e->validator->errors());

            return;
        } catch (FieldRuleException $e) {
            $this->addError('form', $e->getMessage());

            return;
        }

        session()->flash('status', "Purchase order {$order->po_number} saved. Send it for approval when it is ready.");
        $this->redirectRoute('procurement.orders.show', $order, navigate: false);
    }

    public function render(): View
    {
        $lookup = app(ItemLookup::class);
        $itemUnits = [];
        $results = [];
        $total = '0.00';

        foreach ($this->rows as $i => $row) {
            if (ctype_digit($row['item_id'] ?? '') && ($item = $lookup->usable((int) $row['item_id'])) !== null) {
                $itemUnits[$i] = collect([$item->baseUnit, ...$item->uoms->map->unit])->filter()->unique('id')->mapWithKeys(fn ($u) => [$u->id => "{$u->name} ({$u->code})"])->all();
            }

            if (trim($row['search'] ?? '') !== '') {
                $results[$i] = $lookup->search($row['search'], 6)->map(fn ($h) => ['id' => $h->id, 'label' => trim($h->code.' · '.$h->name)])->all();
            }

            if (preg_match('/^\d+(\.\d+)?$/', $row['quantity'] ?? '') === 1 && preg_match('/^\d+(\.\d+)?$/', $row['rate'] ?? '') === 1) {
                $total = bcadd($total, bcmul($row['quantity'], $row['rate'], 2), 2);
            }
        }

        $waiting = [];

        if (ctype_digit($this->locationId) && Auth::user()->can('purchase_requisition.view') && Location::query()->whereKey((int) $this->locationId)->exists()) {
            $used = array_column($this->rows, 'requisition_item_id');
            $waiting = array_values(array_filter($this->openRequisitionLines((int) $this->locationId), fn (array $l) => ! in_array((string) $l['id'], $used, true)));
        }

        $linked = array_filter(array_column($this->rows, 'requisition_item_id'), fn ($id) => ctype_digit((string) $id));
        $numbers = $linked === [] ? [] : DB::table('purchase_requisition_items as ri')->join('purchase_requisitions as r', 'r.id', '=', 'ri.purchase_requisition_id')
            ->where('r.company_id', (int) app(TenantContext::class)->activeCompanyId())->whereIn('ri.id', $linked)->pluck('r.requisition_number', 'ri.id')->all();

        return view('procurement.order-form', [
            'waiting' => array_slice($waiting, 0, 20),
            'requisitionNumbers' => $numbers,
            'branches' => Location::query()->where('status', 'active')->orderBy('name')->pluck('name', 'id')->all(),
            'supplierResults' => trim($this->supplierSearch) === '' ? collect() : app(LedgerLookup::class)->search(LedgerType::Supplier, $this->supplierSearch, 6),
            'itemUnits' => $itemUnits,
            'results' => $results,
            'total' => $total,
            'editing' => $this->orderId !== null,
            'max' => PurchaseOrderService::MAX_LINES,
        ]);
    }
}

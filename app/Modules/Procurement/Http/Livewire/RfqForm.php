<?php

namespace App\Modules\Procurement\Http\Livewire;

use App\Modules\CRM\Exceptions\FieldRuleException;
use App\Modules\Masters\Enums\LedgerType;
use App\Modules\Masters\Services\ItemLookup;
use App\Modules\Masters\Services\LedgerLookup;
use App\Modules\Procurement\Models\Rfq;
use App\Modules\Procurement\Services\RfqService;
use App\Modules\Shared\Models\Location;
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
 * Make (or change a draft of) a request for quotation: the lines, the suppliers to ask, the reply-by date and what they are told. `?requisition=ID` starts it from
 * the open lines of an approved requisition. RfqService checks every value again whatever was sent.
 */
#[Title('Request for quotation')]
class RfqForm extends Component
{
    #[Locked]
    public ?int $rfqId = null;

    public string $locationId = '';

    public string $replyBy = '';

    public string $neededBy = '';

    public string $terms = '';

    public string $remarks = '';

    #[Locked]
    public string $requisitionId = '';

    /** @var list<array<string, string>> */
    public array $rows = [];

    /** @var list<array{id: int, name: string}> */
    #[Locked]
    public array $invited = [];

    public string $supplierSearch = '';

    public function mount(?int $editing = null): void
    {
        $this->replyBy = now()->addDays(3)->toDateString();

        if ($editing !== null) {
            $rfq = Rfq::query()->with(['items', 'suppliers'])->findOrFail($editing);
            Gate::authorize('update', $rfq);

            $this->rfqId = $rfq->id;
            $this->locationId = (string) $rfq->location_id;
            $this->replyBy = $rfq->reply_by->toDateString();
            $this->neededBy = (string) $rfq->needed_by?->toDateString();
            $this->terms = (string) $rfq->terms;
            $this->remarks = (string) $rfq->remarks;
            $this->requisitionId = (string) $rfq->purchase_requisition_id;
            $this->rows = $rfq->items->map(fn ($l) => [
                'key' => Str::random(6), 'item_id' => (string) $l->item_id, 'item_label' => $l->item_name, 'search' => '', 'unit_id' => (string) $l->unit_id,
                'quantity' => rtrim(rtrim((string) $l->quantity, '0'), '.'), 'notes' => (string) $l->notes, 'requisition_item_id' => (string) $l->purchase_requisition_item_id,
            ])->all() ?: [$this->blank()];
            $this->invited = $rfq->suppliers->map(fn ($s) => ['id' => (int) $s->supplier_ledger_id, 'name' => $s->supplier_name])->all();

            return;
        }

        Gate::authorize('create', Rfq::class);
        $this->rows = [$this->blank()];

        $from = (string) request()->query('requisition', '');

        if (ctype_digit($from) && ($start = app(RfqService::class)->fromRequisition((int) $from, Auth::user())) !== null && $start['rows'] !== []) {
            $this->requisitionId = $from;
            $this->locationId = (string) $start['location_id'];
            $this->neededBy = $start['needed_by'];
            $this->rows = array_map(fn (array $r) => ['key' => Str::random(6), 'search' => ''] + $r, $start['rows']);
        }
    }

    /** @return array<string, string> */
    private function blank(): array
    {
        return ['key' => Str::random(6), 'item_id' => '', 'item_label' => '', 'search' => '', 'unit_id' => '', 'quantity' => '', 'notes' => '', 'requisition_item_id' => ''];
    }

    public function addRow(): void
    {
        if (count($this->rows) < RfqService::MAX_LINES) {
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
            $this->rows[$index] = [...$this->rows[$index], 'item_id' => (string) $item->id, 'item_label' => trim($item->code.' · '.$item->name), 'unit_id' => (string) $item->base_unit_id, 'search' => '', 'requisition_item_id' => ''];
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

        if ($supplier !== null && ! collect($this->invited)->contains('id', (int) $supplier->id) && count($this->invited) < Rfq::MAX_SUPPLIERS) {
            $this->invited[] = ['id' => (int) $supplier->id, 'name' => $supplier->name];
        }

        $this->supplierSearch = '';
    }

    public function dropSupplier(int $index): void
    {
        unset($this->invited[$index]);
        $this->invited = array_values($this->invited);
    }

    public function save(RfqService $service): void
    {
        $this->resetErrorBag();

        $input = [
            'location_id' => $this->locationId, 'reply_by' => $this->replyBy, 'needed_by' => $this->neededBy, 'terms' => $this->terms, 'remarks' => $this->remarks,
            'purchase_requisition_id' => $this->requisitionId, 'items' => $this->rows, 'suppliers' => array_column($this->invited, 'id'),
        ];

        try {
            if ($this->rfqId !== null) {
                $rfq = Rfq::query()->findOrFail($this->rfqId);
                Gate::authorize('update', $rfq);
                $rfq = $service->update($rfq, $input, Auth::user());
            } else {
                Gate::authorize('create', Rfq::class);
                $rfq = $service->create($input, Auth::user());
            }
        } catch (ValidationException $e) {
            $this->setErrorBag($e->validator->errors());

            return;
        } catch (FieldRuleException $e) {
            $this->addError('form', $e->getMessage());

            return;
        }

        session()->flash('status', "Request {$rfq->rfq_number} saved. Send it to the suppliers when it is ready.");
        $this->redirectRoute('procurement.rfqs.show', $rfq, navigate: false);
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

        $links = array_values(array_filter(array_map(fn (array $r) => ctype_digit($r['requisition_item_id'] ?? '') ? (int) $r['requisition_item_id'] : null, $this->rows)));

        return view('procurement.rfq-form', [
            'branches' => Location::query()->where('status', 'active')->orderBy('name')->pluck('name', 'id')->all(),
            'itemUnits' => $itemUnits,
            'results' => $results,
            'supplierResults' => trim($this->supplierSearch) === '' ? collect() : app(LedgerLookup::class)->search(LedgerType::Supplier, $this->supplierSearch, 6),
            'requisitionNumbers' => $links === [] ? [] : DB::table('purchase_requisition_items as ri')->join('purchase_requisitions as r', 'r.id', '=', 'ri.purchase_requisition_id')
                ->whereIn('ri.id', $links)->pluck('r.requisition_number', 'ri.id')->all(),
            'editing' => $this->rfqId !== null,
            'max' => RfqService::MAX_LINES,
            'maxSuppliers' => Rfq::MAX_SUPPLIERS,
        ]);
    }
}

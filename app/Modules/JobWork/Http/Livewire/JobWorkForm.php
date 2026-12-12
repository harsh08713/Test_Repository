<?php

namespace App\Modules\JobWork\Http\Livewire;

use App\Modules\CRM\Exceptions\FieldRuleException;
use App\Modules\JobWork\Models\JobWorkOrder;
use App\Modules\JobWork\Services\JobWorkService;
use App\Modules\Masters\Enums\LedgerType;
use App\Modules\Masters\Services\ItemLookup;
use App\Modules\Masters\Services\LedgerLookup;
use App\Modules\Shared\Models\Location;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

/** Make or change a draft job work order: the branch, the job worker, the process, the processed item expected back with the job charge, and the items to send. */
#[Title('Job work order')]
class JobWorkForm extends Component
{
    /** How many suppliers and items the pickers offer. */
    public const PICK_LIMIT = 300;

    #[Locked]
    public ?int $orderId = null;

    /** @var array<string, string> */
    public array $form = [
        'location_id' => '', 'supplier_ledger_id' => '', 'process' => '', 'output_item_id' => '', 'expected_quantity' => '', 'rate' => '', 'order_date' => '', 'expected_date' => '', 'remarks' => '',
    ];

    /** @var array<int, array<string, string>> */
    public array $lines = [];

    public function mount(?JobWorkOrder $editing = null): void
    {
        if ($editing !== null && $editing->exists) {
            Gate::authorize('update', $editing);
            $this->orderId = $editing->id;
            $this->form = [
                'location_id' => (string) $editing->location_id, 'supplier_ledger_id' => (string) $editing->supplier_ledger_id, 'process' => $editing->process,
                'output_item_id' => (string) $editing->output_item_id, 'expected_quantity' => rtrim(rtrim((string) $editing->expected_quantity, '0'), '.'),
                'rate' => rtrim(rtrim((string) $editing->rate, '0'), '.'), 'order_date' => $editing->order_date->toDateString(), 'expected_date' => $editing->expected_date->toDateString(),
                'remarks' => (string) $editing->remarks,
            ];
            $this->lines = $editing->lines()->get()->map(fn ($l): array => ['item_id' => (string) $l->item_id, 'planned_quantity' => rtrim(rtrim((string) $l->planned_quantity, '0'), '.')])->all();

            return;
        }

        Gate::authorize('create', JobWorkOrder::class);
        $branches = Location::query()->where('status', 'active')->orderBy('name')->pluck('id')->all();
        $this->form['location_id'] = count($branches) === 1 ? (string) $branches[0] : '';
        $this->form['order_date'] = now()->toDateString();
        $this->lines = [['item_id' => '', 'planned_quantity' => '']];
    }

    public function addLine(): void
    {
        if (count($this->lines) < JobWorkService::MAX_LINES) {
            $this->lines[] = ['item_id' => '', 'planned_quantity' => ''];
        }
    }

    public function removeLine(int $index): void
    {
        unset($this->lines[$index]);
        $this->lines = array_values($this->lines) ?: [['item_id' => '', 'planned_quantity' => '']];
    }

    public function save(JobWorkService $service): void
    {
        $this->resetErrorBag();
        $input = [...$this->form, 'lines' => $this->lines];

        try {
            if ($this->orderId === null) {
                Gate::authorize('create', JobWorkOrder::class);
                $order = $service->create($input, Auth::user());
            } else {
                $order = JobWorkOrder::query()->findOrFail($this->orderId);
                Gate::authorize('update', $order);
                $order = $service->update($order, $input, Auth::user());
            }
        } catch (ValidationException $e) {
            $this->setErrorBag($e->errors());

            return;
        } catch (FieldRuleException $e) {
            $this->addError('form', $e->getMessage());

            return;
        }

        session()->flash('status', 'Job work order '.$order->order_number.' saved.');
        $this->redirectRoute('job-work.show', $order, navigate: true);
    }

    public function render(LedgerLookup $ledgers, ItemLookup $items): View
    {
        return view('job-work.form', [
            'branches' => Location::query()->where('status', 'active')->orderBy('name')->pluck('name', 'id')->all(),
            'suppliers' => $ledgers->search(LedgerType::Supplier, '', self::PICK_LIMIT)->mapWithKeys(fn ($l): array => [(int) $l->id => (string) $l->name])->all(),
            'itemOptions' => $items->search('', self::PICK_LIMIT)->mapWithKeys(fn ($i): array => [(int) $i->id => trim(($i->code ? $i->code.' · ' : '').$i->name)])->all(),
            'editingNumber' => $this->orderId === null ? null : JobWorkOrder::query()->whereKey($this->orderId)->value('order_number'),
        ]);
    }
}

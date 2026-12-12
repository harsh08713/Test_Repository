<?php

namespace App\Modules\JobWork\Http\Livewire;

use App\Models\User;
use App\Modules\CRM\Exceptions\FieldRuleException;
use App\Modules\Inventory\Exceptions\StockException;
use App\Modules\JobWork\Models\JobWorkOrder;
use App\Modules\JobWork\Services\JobWorkFigures;
use App\Modules\JobWork\Services\JobWorkService;
use App\Modules\Shared\Models\ActivityLog;
use Closure;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * One job work order: what was planned, sent, consumed, returned, lost and is still with the job worker (and its value), the challans, the form to send material, the form to receive what came back,
 * and completing or cancelling. Each form carries an entry key made when it opened, so a double click is one entry.
 */
#[Title('Job work order')]
class JobWorkShow extends Component
{
    #[Locked]
    public int $orderId = 0;

    /** @var array<int|string, array<string, string>> line id => quantity, batch_id */
    public array $sendLines = [];

    public string $sendKey = '';

    public string $goodQuantity = '';

    public string $rejectedQuantity = '';

    public string $rejectReason = '';

    public string $documentNo = '';

    public string $batchNo = '';

    public string $mfgDate = '';

    public string $expiryDate = '';

    /** @var array<int|string, array<string, string>> line id => quantity, batch_id */
    public array $returned = [];

    /** @var array<int|string, string> line id => quantity */
    public array $wasted = [];

    public string $receiveKey = '';

    public string $dialog = '';

    public string $note = '';

    public bool $writeOff = false;

    public function mount(JobWorkOrder $order): void
    {
        Gate::authorize('view', $order);
        $this->orderId = $order->id;
        $this->sendKey = Str::random(20);
        $this->receiveKey = Str::random(20);
    }

    #[Computed]
    public function orderModel(): JobWorkOrder
    {
        $order = JobWorkOrder::query()->with(['location:id,name', 'outputItem:id,name,code,tracking,has_expiry,base_unit_id', 'outputItem.baseUnit:id,code', 'lines.item:id,code,tracking,base_unit_id', 'lines.item.baseUnit:id,code'])
            ->findOrFail($this->orderId);
        Gate::authorize('view', $order);

        return $order;
    }

    private function actor(): User
    {
        return Auth::user();
    }

    public function sendMaterial(JobWorkService $service): void
    {
        Gate::authorize('moveStock', $this->orderModel());

        if ($this->run(fn () => $service->dispatch($this->orderModel(), $this->sendLines, $this->sendKey, $this->actor()), 'Material sent: the delivery challan is ready to print.')) {
            $this->sendLines = [];
            $this->sendKey = Str::random(20);
        }
    }

    public function receiveGoods(JobWorkService $service): void
    {
        Gate::authorize('moveStock', $this->orderModel());
        $input = [
            'good_quantity' => $this->goodQuantity, 'rejected_quantity' => $this->rejectedQuantity, 'reject_reason' => $this->rejectReason, 'document_no' => $this->documentNo,
            'batch_no' => $this->batchNo, 'mfg_date' => $this->mfgDate, 'expiry_date' => $this->expiryDate, 'returned' => $this->returned, 'wasted' => $this->wasted,
        ];

        if ($this->run(fn () => $service->receive($this->orderModel(), $input, $this->receiveKey, $this->actor()), 'Receipt recorded.')) {
            $this->goodQuantity = $this->rejectedQuantity = $this->rejectReason = $this->documentNo = $this->batchNo = $this->mfgDate = $this->expiryDate = '';
            $this->returned = [];
            $this->wasted = [];
            $this->receiveKey = Str::random(20);
        }
    }

    public function openDialog(string $which): void
    {
        $order = $this->orderModel();
        Gate::authorize($which === 'cancel' ? 'cancel' : 'moveStock', $order);
        $this->dialog = in_array($which, ['complete', 'cancel'], true) ? $which : '';
        $this->note = '';
        $this->writeOff = false;
        $this->resetErrorBag();
    }

    public function closeDialog(): void
    {
        $this->dialog = '';
        $this->resetErrorBag();
    }

    public function finishOrder(JobWorkService $service): void
    {
        $order = $this->orderModel();

        if ($this->dialog === 'cancel') {
            Gate::authorize('cancel', $order);
            $done = $this->run(fn () => $service->cancel($order, $this->note, $this->actor()), 'The order is cancelled.', 'note');
        } else {
            Gate::authorize('moveStock', $order);
            $done = $this->run(fn () => $service->complete($order, $this->note, $this->writeOff, $this->actor()), 'The order is completed.');
        }

        if ($done) {
            $this->dialog = '';
        }
    }

    /** Run a service call; show its refusal where a person will see it. Returns whether it worked. */
    private function run(Closure $call, string $done, ?string $reasonField = null): bool
    {
        $this->resetErrorBag();

        try {
            $call();
        } catch (ValidationException $e) {
            $errors = $e->errors();

            if ($reasonField !== null && isset($errors['reason'])) {
                $errors[$reasonField] = $errors['reason'];
            }

            $this->setErrorBag($errors);

            return false;
        } catch (FieldRuleException|StockException $e) {
            $this->addError('workflow', $e->getMessage());

            return false;
        }

        unset($this->orderModel);
        session()->flash('status', $done);

        return true;
    }

    /**
     * Usable batches on hand at the order's branch, per line of an item tracked by batch (soonest expiry first), for sending.
     *
     * @return array<int, array<int, string>> line id => batch id => label
     */
    private function sendBatches(JobWorkOrder $order): array
    {
        $out = [];

        foreach ($order->lines as $line) {
            if ($line->item?->tracking !== 'batch') {
                continue;
            }

            $out[(int) $line->id] = DB::table('stock_balances as s')->join('batches as b', 'b.id', '=', 's.batch_id')
                ->where('s.company_id', $order->company_id)->where('s.location_id', $order->location_id)->where('s.item_id', $line->item_id)->where('s.quantity', '>', 0)
                ->where('b.status', 'active')->whereNull('b.deleted_at')->where(fn ($q) => $q->whereNull('b.expiry_date')->orWhere('b.expiry_date', '>=', now()->toDateString()))
                ->orderByRaw('b.expiry_date is null')->orderBy('b.expiry_date')->orderBy('b.id')->get(['b.id', 'b.batch_no', 'b.expiry_date', 's.quantity'])
                ->mapWithKeys(fn ($r): array => [(int) $r->id => $r->batch_no.($r->expiry_date ? ' · exp '.date('d-m-Y', strtotime((string) $r->expiry_date)) : '').' · '.(rtrim(rtrim((string) $r->quantity, '0'), '.') ?: '0').' on hand'])->all();
        }

        return $out;
    }

    public function render(JobWorkFigures $figures): View
    {
        $order = $this->orderModel();
        $f = $figures->forOrder($order);
        $sentBatchIds = collect($f['lines'])->flatMap(fn (array $l) => $l['batches'])->unique()->values()->all();

        return view('job-work.show', [
            'order' => $order, 'f' => $f, 'states' => JobWorkOrder::STATES,
            'entries' => $order->entries()->with(['movements.line:id,item_name', 'movements.batch:id,batch_no', 'batch:id,batch_no', 'recorder:id,name'])->latest('id')->limit(50)->get(),
            'sendBatches' => $this->sendBatches($order),
            'sentBatchNames' => $sentBatchIds === [] ? [] : DB::table('batches')->whereIn('id', $sentBatchIds)->pluck('batch_no', 'id')->all(),
            'tracked' => $order->outputItem?->tracking === 'batch',
            'canEdit' => Gate::allows('update', $order), 'canMove' => Gate::allows('moveStock', $order), 'canCancel' => Gate::allows('cancel', $order),
            'history' => Gate::allows('viewAudit', $order)
                ? ActivityLog::query()->with('causer')->where('subject_type', $order->getMorphClass())->where('subject_id', $order->id)->latest('id')->limit(30)->get()
                : collect(),
        ]);
    }
}

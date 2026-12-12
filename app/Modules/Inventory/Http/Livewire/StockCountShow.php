<?php

namespace App\Modules\Inventory\Http\Livewire;

use App\Modules\Inventory\Exceptions\StockException;
use App\Modules\Inventory\Models\Batch;
use App\Modules\Inventory\Models\StockCount;
use App\Modules\Inventory\Models\StockCountLine;
use App\Modules\Inventory\Services\CodeResolver;
use App\Modules\Inventory\Services\StockCountFigures;
use App\Modules\Inventory\Services\StockCountPoster;
use App\Modules\Inventory\Services\StockCountService;
use App\Modules\Masters\Models\Item;
use App\Modules\Masters\Services\ItemLookup;
use App\Modules\Shared\Models\ActivityLog;
use App\Modules\Shared\Services\SettingsService;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;
use Throwable;

/**
 * One stock count: the lines to count (scan or search to find one, type what is there), the review of the differences with recounts, the approval
 * panel, and — once approved — what was posted. Every change goes through StockCountService; book figures are not sent to the page while a blind count
 * is still counting.
 */
#[Title('Stock count')]
class StockCountShow extends Component
{
    use WithPagination;

    public const PER_PAGE = 50;

    /** @var array<string, string> */
    public const FILTERS = ['' => 'All lines', 'uncounted' => 'Not counted yet', 'differing' => 'With a difference', 'recount' => 'Worth checking again', 'recounted' => 'Counted again', 'added' => 'Added by hand'];

    #[Locked]
    public int $countId = 0;

    #[Url(as: 'show')]
    public string $filter = '';

    #[Url(as: 'q')]
    public string $search = '';

    public string $scan = '';

    #[Locked]
    public string $scanNote = '';

    // adding a line found on the floor
    public string $addSearch = '';

    public string $addItemId = '';

    public string $addBatchId = '';

    public string $addCost = '';

    // counting a line again (review)
    #[Locked]
    public int $recountLineId = 0;

    public string $recountQuantity = '';

    public string $recountNote = '';

    public string $cancelReason = '';

    public function mount(StockCount $stockCount): void
    {
        Gate::authorize('view', $stockCount);

        $this->countId = $stockCount->id;
    }

    #[Computed]
    public function countModel(): StockCount
    {
        $count = StockCount::query()->with(['location:id,name,code', 'itemGroup:id,name'])->findOrFail($this->countId);
        Gate::authorize('view', $count);

        return $count;
    }

    #[On('approval-changed')]
    public function refreshAfterApproval(): void
    {
        unset($this->countModel);
    }

    public function updating(string $property): void
    {
        if (in_array($property, ['filter', 'search'], true)) {
            $this->resetPage();
        }
    }

    /** What was found on a line while counting. An empty box changes nothing. */
    public function record(int $lineId, string $quantity, StockCountService $service): void
    {
        $this->resetErrorBag("line-{$lineId}");

        if (trim($quantity) === '') {
            return;
        }

        $this->attempt(fn () => $service->record($this->countModel(), $lineId, $quantity, Auth::user()), "line-{$lineId}");
    }

    /** A scanner typed a code (item code, alias or CODE|BATCH): show that line and put the cursor in its box, or offer to add it. */
    public function scanned(CodeResolver $resolver): void
    {
        $this->resetErrorBag();
        $text = $resolver->clean($this->scan);
        $this->scan = '';

        if ($text === '') {
            return;
        }

        $found = $resolver->resolve($text);

        if ($found === null) {
            $this->scanNote = "Nothing answers to “{$text}”.";

            return;
        }

        $item = $found['item'];
        $batch = $found['batch'];
        $line = StockCountLine::query()->where('stock_count_id', $this->countId)->where('item_id', $item->id)
            ->when($batch !== null, fn (Builder $q) => $q->where('batch_id', $batch?->id))->orderBy('id')->first();

        if ($line !== null) {
            $this->filter = '';
            $this->search = $batch !== null ? (string) $batch->batch_no : (string) ($item->code ?? $item->name);
            $this->resetPage();
            $this->scanNote = trim(($found['note'] ?? '').' '.$item->name.($batch ? " · batch {$batch->batch_no}" : '').' is on the count.');
            $this->dispatch('count-line-found', id: $line->id);

            return;
        }

        $this->addItemId = (string) $item->id;
        $this->addBatchId = $batch !== null ? (string) $batch->id : '';
        $this->addSearch = '';
        $this->scanNote = trim(($found['note'] ?? '').' '.$item->name.' is not on this count. Add it below if you found it here.');
    }

    public function pickItem(int $id): void
    {
        $item = Item::query()->where('approval_status', 'approved')->find($id);

        if ($item !== null) {
            $this->addItemId = (string) $item->id;
            $this->addBatchId = '';
            $this->addSearch = '';
        }
    }

    public function clearAdd(): void
    {
        $this->addItemId = $this->addBatchId = $this->addCost = $this->addSearch = '';
    }

    public function addFound(StockCountService $service): void
    {
        $this->resetErrorBag();
        $item = ctype_digit($this->addItemId) ? Item::query()->where('approval_status', 'approved')->find((int) $this->addItemId) : null;

        if ($item === null) {
            $this->addError('add', 'Choose the item you found.');

            return;
        }

        $batch = ctype_digit($this->addBatchId) ? Batch::query()->where('item_id', $item->id)->find((int) $this->addBatchId) : null;
        $cost = trim($this->addCost) === '' ? null : trim($this->addCost);

        $line = $this->attempt(fn () => $service->addLine($this->countModel(), $item, $batch, $cost, Auth::user()), 'add');

        if ($line instanceof StockCountLine) {
            $this->clearAdd();
            $this->filter = '';
            $this->search = (string) ($line->batch_no ?? $line->item_code ?? $line->item_name);
            $this->resetPage();
            $this->scanNote = "{$line->item_name} is on the count now: type what you found.";
            $this->dispatch('count-line-found', id: $line->id);
        }
    }

    public function removeLine(int $lineId, StockCountService $service): void
    {
        $this->resetErrorBag();

        if ($this->attempt(fn () => $service->removeLine($this->countModel(), $lineId, Auth::user()), 'form') !== false) {
            session()->flash('status', 'The line is off the count.');
        }
    }

    public function finishCounting(StockCountService $service): void
    {
        $this->resetErrorBag();

        if ($this->attempt(fn () => $service->finishCounting($this->countModel(), Auth::user()), 'form') !== false) {
            $this->filter = '';
            $this->resetPage();
            session()->flash('status', 'Counting is finished. Check the differences; count a line again if it looks wrong, then send the count for approval.');
        }
    }

    public function backToCounting(StockCountService $service): void
    {
        $this->resetErrorBag();

        if ($this->attempt(fn () => $service->backToCounting($this->countModel(), Auth::user()), 'form') !== false) {
            session()->flash('status', 'The count is open for counting again.');
        }
    }

    public function startRecount(int $lineId): void
    {
        $this->resetErrorBag();
        $line = StockCountLine::query()->where('stock_count_id', $this->countId)->find($lineId);

        if ($line !== null) {
            $this->recountLineId = $line->id;
            $this->recountQuantity = '';
            $this->recountNote = '';
        }
    }

    public function stopRecount(): void
    {
        $this->recountLineId = 0;
        $this->recountQuantity = $this->recountNote = '';
    }

    public function saveRecount(StockCountService $service): void
    {
        $this->resetErrorBag();

        if ($this->attempt(fn () => $service->recount($this->countModel(), $this->recountLineId, $this->recountQuantity, $this->recountNote, Auth::user()), 'recount') !== false) {
            $this->stopRecount();
            session()->flash('status', 'The line was counted again; the first figure is kept beside it.');
        }
    }

    public function cancelCount(StockCountService $service): void
    {
        $this->resetErrorBag();

        if ($this->attempt(fn () => $service->cancel($this->countModel(), $this->cancelReason, Auth::user()), 'cancel') !== false) {
            $this->cancelReason = '';
            session()->flash('status', 'The count is cancelled. Nothing was posted, and its stock can be counted again.');
        }
    }

    /** Post the difference of an approved count whose posting failed at the time. Asking twice is harmless: it is posted once. */
    public function postNow(StockCountPoster $poster): void
    {
        $count = $this->countModel();
        Gate::authorize('approve', $count);   // whoever may approve counts may post an approved one

        try {
            $poster->post($count);
        } catch (Throwable) {
            unset($this->countModel);
            $this->addError('form', 'The difference could not be posted just now; the reason is shown on the page and it is tried again automatically.');

            return;
        }

        unset($this->countModel);
        session()->flash('status', 'The difference is in the stock ledger.');
    }

    public function render(StockCountFigures $figures, SettingsService $settings): View
    {
        $count = $this->countModel();
        $hidden = $count->hidesBook();
        $percent = (int) $settings->get('stock_count.recount_percent', (int) $count->company_id);
        $filter = $hidden && in_array($this->filter, ['differing', 'recount'], true) ? '' : $this->filter;
        $like = '%'.addcslashes(trim($this->search), '%_\\').'%';

        $query = $figures->lines($count)
            ->when(trim($this->search) !== '', fn (Builder $q) => $q->where(fn (Builder $w) => $w->where('item_name', 'like', $like)->orWhere('item_code', 'like', $like)->orWhere('batch_no', 'like', $like)))
            ->when($filter === 'uncounted', fn (Builder $q) => $q->whereNull('counted_quantity'))
            ->when($filter === 'differing', fn (Builder $q) => $q->whereNotNull('counted_quantity')->whereColumn('counted_quantity', '<>', 'book_quantity'))
            ->when($filter === 'recounted', fn (Builder $q) => $q->whereNotNull('first_counted_quantity'))
            ->when($filter === 'added', fn (Builder $q) => $q->where('added', true));

        if ($filter === 'recount') {
            $query = $figures->needingRecount($query, $percent);
        }

        $lines = $query->with('counter:id,name')->orderBy('item_name')->orderBy('batch_no')->orderBy('id')->paginate(self::PER_PAGE);
        $flagged = $hidden || $count->stage !== 'review' ? [] : $figures->needingRecount($figures->lines($count)->whereIn('stock_count_lines.id', $lines->pluck('id')), $percent)
            ->pluck('stock_count_lines.id')->map(fn ($id) => (int) $id)->all();

        $canEdit = Gate::allows('update', $count);
        $addItem = ctype_digit($this->addItemId) ? Item::query()->with('baseUnit:id,code')->find((int) $this->addItemId) : null;

        return view('inventory.counts.show', [
            'count' => $count,
            'lines' => $lines,
            'hidden' => $hidden,
            'flagged' => $flagged,
            'percent' => $percent,
            'summary' => $figures->summary($count),
            'moved' => $count->stage === 'review' || ! $count->isWorkable() ? $figures->movedSince($count) : 0,
            'posted' => $count->posted_at !== null ? $figures->posted($count) : null,
            'canCount' => $canEdit && $count->isWorkable(),
            'canPost' => $count->isApproved() && $count->isOpen() && $count->posted_at === null && Gate::allows('approve', $count),
            'addItem' => $addItem,
            'addResults' => trim($this->addSearch) === '' ? collect() : app(ItemLookup::class)->search($this->addSearch, 6),
            'addBatches' => $addItem?->tracking === 'batch' ? Batch::query()->where('item_id', $addItem->id)->orderBy('batch_no')->get(['id', 'batch_no', 'expiry_date', 'status']) : collect(),
            'recountLine' => $this->recountLineId > 0 ? StockCountLine::query()->where('stock_count_id', $count->id)->find($this->recountLineId) : null,
            'history' => Gate::allows('viewAudit', $count)
                ? ActivityLog::query()->with('causer')->where('subject_type', $count->getMorphClass())->where('subject_id', $count->id)->latest('id')->limit(30)->get()
                : collect(),
        ]);
    }

    /**
     * Run a service call and turn its refusal into a message under `$errorKey`. Returns what the call returned, or false when it was refused.
     *
     * @template T
     *
     * @param  callable(): T  $call
     * @return T|false
     */
    private function attempt(callable $call, string $errorKey): mixed
    {
        try {
            $result = $call();
        } catch (StockException $e) {
            $this->addError($errorKey, $e->getMessage());

            return false;
        } finally {
            unset($this->countModel);
        }

        return $result;
    }
}

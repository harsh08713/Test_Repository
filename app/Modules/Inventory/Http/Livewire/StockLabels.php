<?php

namespace App\Modules\Inventory\Http\Livewire;

use App\Modules\Inventory\Http\Controllers\LabelController;
use App\Modules\Inventory\Models\Batch;
use App\Modules\Inventory\Services\LabelCodes;
use App\Modules\Masters\Models\Item;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Choose items (or batches that have stock) and print their labels: a sheet of 24 for an A4 printer or one label at a time for a roll printer, with a barcode and a QR code each. This page only
 * picks; `LabelController` makes the labels and checks every id again.
 */
#[Title('Labels')]
class StockLabels extends Component
{
    public const LIST_LIMIT = 50;

    #[Url(as: 'kind')]
    public string $kind = 'item';

    #[Url(as: 'q')]
    public string $search = '';

    public string $layout = 'sheet';

    public string $copies = '1';

    /** @var array<int, string> the ids ticked (text from a browser: checked again before use) */
    public array $selected = [];

    public function mount(): void
    {
        abort_unless(Gate::allows('viewAny', Item::class) || Gate::allows('viewAny', Batch::class), 403);

        // start on what the person may print
        $this->kind = $this->allowed($this->kind) ? $this->kind : ($this->allowed('item') ? 'item' : 'batch');
    }

    public function updatedKind(): void
    {
        $this->kind = $this->allowed($this->kind) ? $this->kind : ($this->allowed('item') ? 'item' : 'batch');
        $this->selected = [];   // ids of one kind mean nothing for the other
    }

    public function selectNone(): void
    {
        $this->selected = [];
    }

    private function allowed(string $kind): bool
    {
        return match ($kind) {
            'item' => Gate::allows('viewAny', Item::class),
            'batch' => Gate::allows('viewAny', Batch::class),
            default => false,
        };
    }

    public function render(): View
    {
        $like = '%'.addcslashes(trim($this->search), '%_\\').'%';
        $term = trim($this->search) !== '';
        $rows = [];

        if ($this->kind === 'batch') {
            $rows = Batch::query()->with('item:id,code,name')
                ->whereIn('id', DB::table('stock_balances')->where('quantity', '>', 0)->whereNotNull('batch_id')->select('batch_id'))
                ->when($term, fn (Builder $q) => $q->where(fn (Builder $w) => $w->where('batch_no', 'like', $like)->orWhereHas('item', fn ($i) => $i->where('name', 'like', $like)->orWhere('code', 'like', $like))))
                ->orderBy('item_id')->orderBy('batch_no')->limit(self::LIST_LIMIT)->get()->all();
        } else {
            $rows = Item::query()->with('baseUnit:id,code')
                ->when($term, fn (Builder $q) => $q->where(fn (Builder $w) => $w->where('name', 'like', $like)->orWhere('code', 'like', $like)))
                ->orderBy('name')->orderBy('id')->limit(self::LIST_LIMIT)->get()->all();
        }

        $ids = array_values(array_unique(array_filter(array_map('intval', array_filter($this->selected, 'is_scalar')), fn (int $id): bool => $id > 0)));
        $ids = array_slice($ids, 0, LabelCodes::MAX_LABELS);
        $layout = array_key_exists($this->layout, LabelController::LAYOUTS) ? $this->layout : 'sheet';
        $copies = ctype_digit($this->copies) ? max(1, min(50, (int) $this->copies)) : 1;
        $query = ['kind' => $this->kind, 'ids' => implode(',', $ids), 'layout' => $layout, 'copies' => $copies];

        return view('inventory.labels', [
            'rows' => $rows, 'layouts' => LabelController::LAYOUTS, 'chosen' => count($ids), 'limit' => self::LIST_LIMIT, 'max' => LabelCodes::MAX_LABELS,
            'printUrl' => $ids === [] ? null : route('inventory.labels.print', $query),
            'pdfUrl' => $ids === [] ? null : route('inventory.labels.print', [...$query, 'format' => 'pdf']),
            'canItems' => $this->allowed('item'), 'canBatches' => $this->allowed('batch'),
        ]);
    }
}

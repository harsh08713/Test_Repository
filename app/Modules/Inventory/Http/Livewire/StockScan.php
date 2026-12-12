<?php

namespace App\Modules\Inventory\Http\Livewire;

use App\Modules\Inventory\Models\Batch;
use App\Modules\Inventory\Services\CodeResolver;
use App\Modules\Masters\Models\Item;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * Scan or type a code and see the item (or batch) and what is on hand, at the branches the person works in. A keyboard-style scanner types the code and presses Enter; on a phone the camera can
 * read it where the browser supports it. It only looks: nothing is changed.
 */
#[Title('Scan')]
class StockScan extends Component
{
    public string $code = '';

    public function mount(): void
    {
        Gate::authorize('viewAny', Batch::class);
    }

    /** Runs when Enter is pressed (a scanner ends with it) or the camera has read a code: the new text is already here, so there is only to tidy it. */
    public function lookup(CodeResolver $resolver): void
    {
        $this->code = $resolver->clean($this->code);
    }

    public function clear(): void
    {
        $this->code = '';
    }

    public function render(CodeResolver $resolver): View
    {
        $searched = $resolver->clean($this->code) !== '';
        $found = $searched ? $resolver->resolve($this->code) : null;

        return view('inventory.scan', [
            'searched' => $searched,
            'found' => $found,
            'stock' => $found === null ? collect() : $resolver->stock($found['item'], $found['batch']),
            'canOpenItem' => $found !== null && Gate::allows('view', $found['item']),
            'canLabel' => Gate::allows('viewAny', Item::class) || Gate::allows('viewAny', Batch::class),
        ]);
    }
}

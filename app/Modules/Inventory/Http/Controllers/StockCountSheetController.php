<?php

namespace App\Modules\Inventory\Http\Controllers;

use App\Modules\Inventory\Models\StockCount;
use App\Modules\Inventory\Models\StockCountLine;
use App\Modules\Shared\Models\Company;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

/**
 * The count sheet of a stock count as a PDF, for counting on paper: every line with a box to write in, and the book figure only when the count is not
 * blind (or counting is finished). Found through the branch scope (another company's or branch's count is "not found"); it changes nothing.
 */
class StockCountSheetController
{
    public function __invoke(int $stockCount): Response
    {
        $count = StockCount::query()->with(['location:id,name,code', 'itemGroup:id,name'])->findOrFail($stockCount);
        Gate::authorize('view', $count);

        $lines = StockCountLine::query()->where('stock_count_id', $count->id)->orderBy('item_name')->orderBy('batch_no')->orderBy('id')
            ->get(['id', 'item_code', 'item_name', 'batch_no', 'unit_code', 'book_quantity', 'counted_quantity']);

        return Pdf::loadView('inventory.counts.sheet-pdf', [
            'count' => $count, 'lines' => $lines, 'hidden' => $count->hidesBook(), 'company' => Company::query()->find($count->company_id),
        ])->setPaper('a4')->setOption('isRemoteEnabled', false)->setOption('defaultFont', 'DejaVu Sans')
            ->download(Str::slug(str_replace('/', '-', $count->count_number), '-', null).'-sheet.pdf');
    }
}

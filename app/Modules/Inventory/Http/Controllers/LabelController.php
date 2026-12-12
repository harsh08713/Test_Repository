<?php

namespace App\Modules\Inventory\Http\Controllers;

use App\Modules\Inventory\Models\Batch;
use App\Modules\Inventory\Services\LabelCodes;
use App\Modules\Masters\Models\Item;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\View\View;

/**
 * Prints labels for items or batches, as a page the browser prints or as a PDF. The person must be allowed to see what is printed (items: `item.view`; batches: `stock.view`), every id is looked up
 * through the company-scoped models (another company's id is simply not found), at most `LabelCodes::MAX_LABELS` labels are made, and nothing is changed by printing. The two layouts are an A4 sheet
 * of 24 (3 × 8, 64 × 33.9 mm) and one label per page for a roll printer (50 × 25 mm).
 */
class LabelController
{
    public const LAYOUTS = ['sheet' => 'A4 sheet, 24 to a page (64 × 33.9 mm)', 'small' => 'Roll printer, one per label (50 × 25 mm)'];

    public function print(Request $request, LabelCodes $codes): View|Response
    {
        $data = $request->validate([
            'kind' => ['required', 'in:item,batch'],
            'ids' => ['required', 'string', 'max:2000', 'regex:/^\d{1,12}(,\d{1,12})*$/'],
            'layout' => ['nullable', 'in:sheet,small'],
            'copies' => ['nullable', 'integer', 'min:1', 'max:50'],
            'format' => ['nullable', 'in:html,pdf'],
        ]);

        $kind = $data['kind'];
        Gate::authorize('viewAny', $kind === 'item' ? Item::class : Batch::class);

        $ids = array_slice(array_values(array_unique(array_map('intval', explode(',', $data['ids'])))), 0, LabelCodes::MAX_LABELS);
        $made = $kind === 'item'
            ? $codes->forItems(Item::query()->with('baseUnit:id,code')->whereKey($ids)->orderBy('name')->orderBy('id')->get())
            : $codes->forBatches(Batch::query()->with('item:id,code,name,base_unit_id')->whereKey($ids)->orderBy('item_id')->orderBy('batch_no')->get());

        abort_if($made['labels'] === [] && $made['skipped'] === [], 404);

        $copies = min((int) ($data['copies'] ?? 1), max(1, intdiv(LabelCodes::MAX_LABELS, max(1, count($made['labels'])))));
        $labels = [];

        foreach ($made['labels'] as $label) {
            for ($i = 0; $i < $copies; $i++) {
                $labels[] = $label;
            }
        }

        $layout = ($data['layout'] ?? 'sheet') === 'small' ? 'small' : 'sheet';
        $view = ['labels' => $labels, 'skipped' => $made['skipped'], 'layout' => $layout, 'kind' => $kind, 'pdf' => false];

        if (($data['format'] ?? 'html') !== 'pdf') {
            return view('inventory.labels-print', $view);
        }

        abort_if($labels === [], 422, 'None of the chosen records has a code to print.');

        return Pdf::loadView('inventory.labels-print', [...$view, 'pdf' => true])
            ->setPaper($layout === 'small' ? [0, 0, 141.73, 70.87] : 'a4')   // 50 × 25 mm in points, or A4
            ->setOption('isRemoteEnabled', false)->setOption('defaultFont', 'DejaVu Sans')
            ->download('labels-'.Str::plural($kind).'-'.now()->format('Ymd-His').'.pdf');
    }
}

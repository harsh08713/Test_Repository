<?php

namespace App\Modules\JobWork\Http\Controllers;

use App\Modules\JobWork\Models\JobWorkEntry;
use App\Modules\JobWork\Models\JobWorkOrder;
use App\Modules\Shared\Models\Company;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

/**
 * The delivery challan a dispatch travels on, as a PDF: who sends, to whom, what (item, quantity, batch, value) and why — **not a sale: sent for job work and to be returned**. The person must be
 * allowed to see the order; the entry is found through its order (so another company's or branch's challan is "not found"). It is made from the stored entry and never changes.
 */
class JobWorkChallanController
{
    public function __invoke(int $entry): Response
    {
        $dispatch = JobWorkEntry::query()->where('kind', 'dispatch')->findOrFail($entry);
        $order = JobWorkOrder::query()->with(['location', 'supplier'])->findOrFail($dispatch->job_work_order_id);   // the branch scope: a branch the person does not work in is a 404
        Gate::authorize('view', $order);

        $lines = $dispatch->movements()->with(['line:id,item_name,item_id', 'line.item:id,code,hsn_code,base_unit_id', 'line.item.baseUnit:id,code', 'batch:id,batch_no'])->get();

        return Pdf::loadView('job-work.challan-pdf', [
            'order' => $order, 'dispatch' => $dispatch, 'lines' => $lines, 'company' => Company::query()->find($order->company_id),
        ])->setPaper('a4')->setOption('isRemoteEnabled', false)->setOption('defaultFont', 'DejaVu Sans')
            ->download(Str::slug(str_replace('/', '-', (string) $dispatch->challan_no), '-', null).'.pdf');
    }
}

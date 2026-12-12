<?php

namespace App\Modules\Procurement\Http\Controllers;

use App\Modules\Procurement\Models\PurchaseReturn;
use App\Modules\Shared\Models\Company;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

/**
 * The return note and debit note of a purchase return, as a PDF: who sends back what, to whom, against which receipt, at what value — titled a draft until the
 * return is approved. Found through the branch scope (another company's or branch's return is "not found"); made from the stored return.
 */
class PurchaseReturnPdfController
{
    public function __invoke(int $purchaseReturn): Response
    {
        $return = PurchaseReturn::query()->with(['location', 'supplier', 'grn', 'purchaseOrder', 'items.unit:id,code', 'items.item:id,code,hsn_code'])->findOrFail($purchaseReturn);
        Gate::authorize('view', $return);

        return Pdf::loadView('procurement.return-pdf', ['return' => $return, 'company' => Company::query()->find($return->company_id)])
            ->setPaper('a4')->setOption('isRemoteEnabled', false)->setOption('defaultFont', 'DejaVu Sans')
            ->download(Str::slug(str_replace('/', '-', $return->return_number), '-', null).'.pdf');
    }
}

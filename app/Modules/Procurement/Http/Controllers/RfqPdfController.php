<?php

namespace App\Modules\Procurement\Http\Controllers;

use App\Modules\Procurement\Models\Rfq;
use App\Modules\Procurement\Models\RfqSupplier;
use App\Modules\Shared\Models\Company;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

/**
 * The request for quotation as one supplier is given it: the lines to price (no other supplier's name or price), where the goods go, the reply-by date and the
 * terms — titled a draft until the request is sent. Found through the branch scope (another company's or branch's request is "not found").
 */
class RfqPdfController
{
    public function __invoke(int $rfq, int $supplier): Response
    {
        $request = Rfq::query()->with(['location', 'items.unit:id,code', 'items.item:id,code,hsn_code'])->findOrFail($rfq);
        Gate::authorize('view', $request);
        $asked = RfqSupplier::query()->with('supplier')->where('rfq_id', $request->id)->whereKey($supplier)->firstOrFail();

        return Pdf::loadView('procurement.rfq-pdf', ['rfq' => $request, 'asked' => $asked, 'company' => Company::query()->find($request->company_id)])
            ->setPaper('a4')->setOption('isRemoteEnabled', false)->setOption('defaultFont', 'DejaVu Sans')
            ->download(Str::slug(str_replace('/', '-', $request->rfq_number).'-'.$asked->supplier_name, '-', null).'.pdf');
    }
}

<?php

namespace App\Modules\Delivery\Http\Controllers;

use App\Modules\Delivery\Models\Shipment;
use App\Modules\Inventory\Services\LabelCodes;
use App\Modules\Shared\Models\Company;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

/**
 * The parcel labels of a shipment, one A6 page per package ("2 of 3"): who it goes to, from where, the shipment and invoice numbers, the carrier and its tracking
 * number, with a barcode of the shipment number (LabelCodes). Found through the branch scope and asked of the shipment's own policy; it changes nothing.
 */
class ShipmentLabelController
{
    public const MAX_LABELS = 200;

    public function __invoke(int $shipment, LabelCodes $codes): Response
    {
        $model = Shipment::query()->with(['carrier', 'location', 'invoice:id,invoice_number'])->findOrFail($shipment);
        Gate::authorize('view', $model);

        return Pdf::loadView('delivery.labels-pdf', [
            'shipment' => $model,
            'company' => Company::query()->find($model->company_id),
            'barcode' => $codes->barcodeUri($model->shipment_number),
            'count' => min($model->packages, self::MAX_LABELS),
        ])->setPaper('a6')->setOption('isRemoteEnabled', false)->setOption('defaultFont', 'DejaVu Sans')
            ->download(Str::slug(str_replace('/', '-', $model->shipment_number), '-', null).'-labels.pdf');
    }
}

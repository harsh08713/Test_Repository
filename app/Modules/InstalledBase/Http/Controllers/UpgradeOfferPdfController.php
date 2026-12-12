<?php

namespace App\Modules\InstalledBase\Http\Controllers;

use App\Modules\InstalledBase\Models\UpgradeOffer;
use App\Modules\Shared\Models\Company;
use App\Modules\Shared\Services\GstRegistrations;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

/**
 * The offer as the customer receives it (A4): the company and the branch's GST registration, the new machines with GST, the buyback of the old ones, the net
 * payable, the validity and the terms. A draft or one waiting for approval is marked so. Found through the branch scope and asked of the offer's own policy;
 * it changes nothing.
 */
class UpgradeOfferPdfController
{
    public function __invoke(int $offer, GstRegistrations $registrations): Response
    {
        $model = UpgradeOffer::query()->with(['items.unit:id,code', 'buybacks', 'location', 'customer.addresses'])->findOrFail($offer);
        Gate::authorize('view', $model);

        return Pdf::loadView('installed-base.offer-pdf', [
            'offer' => $model,
            'company' => Company::query()->find($model->company_id),
            'gstin' => $registrations->forBranch($model->location_id)['gstin'],
            'address' => $model->customer?->addresses->sortByDesc('is_default_billing')->first(),
            'final' => $model->isApproved(),
        ])->setPaper('a4')->setOption('isRemoteEnabled', false)->setOption('defaultFont', 'DejaVu Sans')
            ->download(Str::slug(str_replace('/', '-', $model->offer_number), '-', null).'.pdf');
    }
}

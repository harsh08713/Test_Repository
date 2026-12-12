<?php

use App\Modules\Procurement\Http\Controllers\PurchaseReturnPdfController;
use App\Modules\Procurement\Http\Controllers\RfqPdfController;
use App\Modules\Procurement\Http\Livewire\GrnForm;
use App\Modules\Procurement\Http\Livewire\GrnList;
use App\Modules\Procurement\Http\Livewire\GrnShow;
use App\Modules\Procurement\Http\Livewire\PurchaseDashboardPage;
use App\Modules\Procurement\Http\Livewire\PurchaseOrderForm;
use App\Modules\Procurement\Http\Livewire\PurchaseOrderList;
use App\Modules\Procurement\Http\Livewire\PurchaseOrderShow;
use App\Modules\Procurement\Http\Livewire\PurchaseRequisitionForm;
use App\Modules\Procurement\Http\Livewire\PurchaseRequisitionList;
use App\Modules\Procurement\Http\Livewire\PurchaseRequisitionShow;
use App\Modules\Procurement\Http\Livewire\PurchaseReturnForm;
use App\Modules\Procurement\Http\Livewire\PurchaseReturnList;
use App\Modules\Procurement\Http\Livewire\PurchaseReturnShow;
use App\Modules\Procurement\Http\Livewire\ReorderList;
use App\Modules\Procurement\Http\Livewire\RfqForm;
use App\Modules\Procurement\Http\Livewire\RfqList;
use App\Modules\Procurement\Http\Livewire\RfqShow;
use App\Modules\Procurement\Http\Livewire\VendorScorecard;
use Illuminate\Support\Facades\Route;

// Fixed paths come before the {id} ones; an edit parameter is not named like a form property.
Route::middleware('auth')->prefix('procurement')->name('procurement.')->group(function () {
    Route::livewire('/dashboard', PurchaseDashboardPage::class)->name('dashboard');
    Route::livewire('/orders', PurchaseOrderList::class)->name('orders.index');
    Route::livewire('/orders/create', PurchaseOrderForm::class)->name('orders.create');
    Route::livewire('/orders/{purchaseOrder}', PurchaseOrderShow::class)->whereNumber('purchaseOrder')->name('orders.show');
    Route::livewire('/orders/{editing}/edit', PurchaseOrderForm::class)->whereNumber('editing')->name('orders.edit');

    Route::livewire('/receipts', GrnList::class)->name('grns.index');
    Route::livewire('/receipts/receive/{order}', GrnForm::class)->whereNumber('order')->name('grns.create');
    Route::livewire('/receipts/{grn}', GrnShow::class)->whereNumber('grn')->name('grns.show');
    Route::livewire('/receipts/{editing}/edit', GrnForm::class)->whereNumber('editing')->name('grns.edit');

    // A return is made from a receipt: the create path names the receipt; the debit note is a PDF of the stored return.
    Route::livewire('/returns', PurchaseReturnList::class)->name('returns.index');
    Route::livewire('/returns/from/{grn}', PurchaseReturnForm::class)->whereNumber('grn')->name('returns.create');
    Route::livewire('/returns/{purchaseReturn}', PurchaseReturnShow::class)->whereNumber('purchaseReturn')->name('returns.show');
    Route::livewire('/returns/{editing}/edit', PurchaseReturnForm::class)->whereNumber('editing')->name('returns.edit');
    Route::get('/returns/{purchaseReturn}/debit-note.pdf', PurchaseReturnPdfController::class)->whereNumber('purchaseReturn')->middleware('throttle:30,1,purchase-return-pdf')->name('returns.pdf');

    // Requisitions (indents): raised by a department, approved, then ordered by Purchase on purchase orders.
    Route::livewire('/requisitions', PurchaseRequisitionList::class)->name('requisitions.index');
    Route::livewire('/requisitions/create', PurchaseRequisitionForm::class)->name('requisitions.create');
    Route::livewire('/requisitions/{purchaseRequisition}', PurchaseRequisitionShow::class)->whereNumber('purchaseRequisition')->name('requisitions.show');
    Route::livewire('/requisitions/{editing}/edit', PurchaseRequisitionForm::class)->whereNumber('editing')->name('requisitions.edit');

    // Requests for quotation: the same lines put to several suppliers, their prices compared, a supplier chosen per line, the purchase orders made from the choice.
    Route::livewire('/rfqs', RfqList::class)->name('rfqs.index');
    Route::livewire('/rfqs/create', RfqForm::class)->name('rfqs.create');
    Route::livewire('/rfqs/{rfq}', RfqShow::class)->whereNumber('rfq')->name('rfqs.show');
    Route::livewire('/rfqs/{editing}/edit', RfqForm::class)->whereNumber('editing')->name('rfqs.edit');
    Route::get('/rfqs/{rfq}/suppliers/{supplier}/request.pdf', RfqPdfController::class)->whereNumber(['rfq', 'supplier'])->middleware('throttle:30,1,rfq-pdf')->name('rfqs.pdf');

    Route::livewire('/reorder', ReorderList::class)->name('reorder');
    Route::livewire('/vendor-performance', VendorScorecard::class)->name('vendors');
});

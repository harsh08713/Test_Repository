<?php

use App\Modules\Delivery\Http\Controllers\ShipmentLabelController;
use App\Modules\Delivery\Http\Livewire\CarrierList;
use App\Modules\Delivery\Http\Livewire\MyDeliveries;
use App\Modules\Delivery\Http\Livewire\ShipmentForm;
use App\Modules\Delivery\Http\Livewire\ShipmentList;
use App\Modules\Delivery\Http\Livewire\ShipmentShow;
use Illuminate\Support\Facades\Route;

// Fixed paths come before the {id} ones; an edit parameter is not named like a form property.
Route::middleware('auth')->prefix('deliveries')->name('delivery.')->group(function () {
    Route::livewire('/', ShipmentList::class)->name('shipments.index');
    Route::livewire('/create', ShipmentForm::class)->name('shipments.create');
    Route::livewire('/mine', MyDeliveries::class)->name('mine');
    Route::livewire('/carriers', CarrierList::class)->name('carriers');
    Route::livewire('/{shipment}', ShipmentShow::class)->whereNumber('shipment')->name('shipments.show');
    Route::livewire('/{editing}/edit', ShipmentForm::class)->whereNumber('editing')->name('shipments.edit');
    Route::get('/{shipment}/labels.pdf', ShipmentLabelController::class)->whereNumber('shipment')->middleware('throttle:30,1,shipment-labels')->name('shipments.label');
});

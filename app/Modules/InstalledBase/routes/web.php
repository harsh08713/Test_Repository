<?php

use App\Modules\InstalledBase\Http\Controllers\UpgradeOfferPdfController;
use App\Modules\InstalledBase\Http\Livewire\MachineForm;
use App\Modules\InstalledBase\Http\Livewire\MachineList;
use App\Modules\InstalledBase\Http\Livewire\MachineShow;
use App\Modules\InstalledBase\Http\Livewire\OfferForm;
use App\Modules\InstalledBase\Http\Livewire\OfferList;
use App\Modules\InstalledBase\Http\Livewire\OfferShow;
use Illuminate\Support\Facades\Route;

// Fixed paths come before the {id} ones; an edit parameter is not named like a form property.
Route::middleware('auth')->prefix('installed-base')->name('installed-base.')->group(function () {
    Route::livewire('/', MachineList::class)->name('machines.index');
    Route::livewire('/create', MachineForm::class)->name('machines.create');
    Route::livewire('/offers', OfferList::class)->name('offers.index');
    Route::livewire('/offers/create', OfferForm::class)->name('offers.create');
    Route::livewire('/offers/{offer}', OfferShow::class)->whereNumber('offer')->name('offers.show');
    Route::livewire('/offers/{editing}/edit', OfferForm::class)->whereNumber('editing')->name('offers.edit');
    Route::get('/offers/{offer}/offer.pdf', UpgradeOfferPdfController::class)->whereNumber('offer')->middleware('throttle:30,1,upgrade-offer-pdf')->name('offers.pdf');
    Route::livewire('/{machine}', MachineShow::class)->whereNumber('machine')->name('machines.show');
    Route::livewire('/{editing}/edit', MachineForm::class)->whereNumber('editing')->name('machines.edit');
});

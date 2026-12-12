<?php

use App\Modules\JobWork\Http\Controllers\JobWorkChallanController;
use App\Modules\JobWork\Http\Livewire\JobWorkForm;
use App\Modules\JobWork\Http\Livewire\JobWorkItc04;
use App\Modules\JobWork\Http\Livewire\JobWorkList;
use App\Modules\JobWork\Http\Livewire\JobWorkShow;
use Illuminate\Support\Facades\Route;

// Fixed paths ("create") come before {order}; an edit parameter is not named like a form property.
Route::middleware('auth')->prefix('job-work')->name('job-work.')->group(function () {
    Route::livewire('/', JobWorkList::class)->name('index');
    Route::livewire('/create', JobWorkForm::class)->name('create');
    Route::livewire('/itc-04', JobWorkItc04::class)->name('itc04');
    Route::livewire('/{order}', JobWorkShow::class)->whereNumber('order')->name('show');
    Route::livewire('/{editing}/edit', JobWorkForm::class)->whereNumber('editing')->name('edit');
    Route::get('/challans/{entry}', JobWorkChallanController::class)->whereNumber('entry')->name('challan');
});

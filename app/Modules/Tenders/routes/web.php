<?php

use App\Modules\Tenders\Http\Livewire\TenderForm;
use App\Modules\Tenders\Http\Livewire\TenderList;
use App\Modules\Tenders\Http\Livewire\TenderShow;
use Illuminate\Support\Facades\Route;

// Fixed paths come before the {id} ones; an edit parameter is not named like a form property.
Route::middleware('auth')->prefix('tenders')->name('tenders.')->group(function () {
    Route::livewire('/', TenderList::class)->name('index');
    Route::livewire('/create', TenderForm::class)->name('create');
    Route::livewire('/{tender}', TenderShow::class)->whereNumber('tender')->name('show');
    Route::livewire('/{editing}/edit', TenderForm::class)->whereNumber('editing')->name('edit');
});

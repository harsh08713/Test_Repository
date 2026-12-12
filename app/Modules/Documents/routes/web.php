<?php

use App\Modules\Documents\Http\Controllers\DocumentDownloadController;
use App\Modules\Documents\Http\Livewire\DocumentList;
use Illuminate\Support\Facades\Route;

Route::middleware('auth')->prefix('documents')->name('documents.')->group(function () {
    Route::livewire('/', DocumentList::class)->name('index');
    Route::get('/{document}/versions/{version}', DocumentDownloadController::class)->whereNumber(['document', 'version'])->middleware('throttle:60,1')->name('download');
});

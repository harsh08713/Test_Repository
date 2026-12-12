<?php

use App\Modules\Calls\Http\Controllers\CallRecordingController;
use App\Modules\Calls\Http\Livewire\CallCheckList;
use App\Modules\Calls\Http\Livewire\CallDashboard;
use App\Modules\Calls\Http\Livewire\CallList;
use App\Modules\Calls\Http\Livewire\CallShow;
use App\Modules\Calls\Http\Livewire\MyCalls;
use Illuminate\Support\Facades\Route;

Route::middleware('auth')->prefix('calls')->name('calls.')->group(function () {
    // fixed paths come before {call}
    Route::livewire('/', CallList::class)->name('index');
    Route::livewire('/mine', MyCalls::class)->name('mine');
    Route::livewire('/dashboard', CallDashboard::class)->name('dashboard');
    Route::livewire('/checklist', CallCheckList::class)->name('checklist');
    Route::livewire('/{call}', CallShow::class)->whereNumber('call')->name('show');
    // an <audio> element asks for a recording in several ranges: a limit of its own, not shared with the other staff routes
    Route::get('/{call}/recording', CallRecordingController::class)->whereNumber('call')->middleware('throttle:120,1,call-recording')->name('recording');
});

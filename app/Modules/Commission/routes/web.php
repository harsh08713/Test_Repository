<?php

use App\Modules\Commission\Http\Livewire\CommissionPlans;
use App\Modules\Commission\Http\Livewire\CommissionPlanShow;
use App\Modules\Commission\Http\Livewire\CommissionRuns;
use App\Modules\Commission\Http\Livewire\CommissionRunShow;
use App\Modules\Commission\Http\Livewire\MyCommission;
use Illuminate\Support\Facades\Route;

Route::middleware('auth')->prefix('commission')->name('commission.')->group(function () {
    Route::livewire('/', MyCommission::class)->name('mine');
    Route::livewire('/schemes', CommissionPlans::class)->name('plans');
    Route::livewire('/schemes/{plan}', CommissionPlanShow::class)->whereNumber('plan')->name('plans.show');
    Route::livewire('/runs', CommissionRuns::class)->name('runs.index');
    Route::livewire('/runs/{run}', CommissionRunShow::class)->whereNumber('run')->name('runs.show');
});

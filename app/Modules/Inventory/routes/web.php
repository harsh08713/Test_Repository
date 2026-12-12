<?php

use App\Modules\Inventory\Http\Controllers\LabelController;
use App\Modules\Inventory\Http\Controllers\StockCountSheetController;
use App\Modules\Inventory\Http\Livewire\BatchList;
use App\Modules\Inventory\Http\Livewire\InventoryDashboardPage;
use App\Modules\Inventory\Http\Livewire\StockBalanceList;
use App\Modules\Inventory\Http\Livewire\StockCountForm;
use App\Modules\Inventory\Http\Livewire\StockCountList;
use App\Modules\Inventory\Http\Livewire\StockCountShow;
use App\Modules\Inventory\Http\Livewire\StockEntryForm;
use App\Modules\Inventory\Http\Livewire\StockLabels;
use App\Modules\Inventory\Http\Livewire\StockLedgerList;
use App\Modules\Inventory\Http\Livewire\StockScan;
use Illuminate\Support\Facades\Route;

Route::middleware('auth')->prefix('inventory')->name('inventory.')->group(function () {
    Route::livewire('/dashboard', InventoryDashboardPage::class)->name('dashboard');
    Route::livewire('/stock', StockBalanceList::class)->name('stock');
    Route::livewire('/movements', StockLedgerList::class)->name('movements');
    Route::livewire('/batches', BatchList::class)->name('batches');
    Route::livewire('/entry', StockEntryForm::class)->name('entry');
    Route::livewire('/scan', StockScan::class)->name('scan');
    Route::livewire('/labels', StockLabels::class)->name('labels');
    Route::get('/labels/print', [LabelController::class, 'print'])->middleware('throttle:30,1')->name('labels.print');

    // Stock counts: fixed paths before the {id} ones.
    Route::livewire('/counts', StockCountList::class)->name('counts.index');
    Route::livewire('/counts/create', StockCountForm::class)->name('counts.create');
    Route::livewire('/counts/{stockCount}', StockCountShow::class)->whereNumber('stockCount')->name('counts.show');
    Route::get('/counts/{stockCount}/sheet', StockCountSheetController::class)->whereNumber('stockCount')->middleware('throttle:30,1,count-sheet')->name('counts.sheet');
});

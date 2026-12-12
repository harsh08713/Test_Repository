<?php

use App\Modules\Accounting\Http\Controllers\CollectionLetterPdfController;
use App\Modules\Accounting\Http\Livewire\AutomaticPosting;
use App\Modules\Accounting\Http\Livewire\BookControls;
use App\Modules\Accounting\Http\Livewire\OutstandingList;
use App\Modules\Accounting\Http\Livewire\PartyOutstanding;
use App\Modules\Accounting\Http\Livewire\VoucherForm;
use App\Modules\Accounting\Http\Livewire\VoucherList;
use App\Modules\Accounting\Http\Livewire\VoucherShow;
use Illuminate\Support\Facades\Route;

Route::middleware('auth')->prefix('accounts')->name('accounts.')->group(function () {
    Route::livewire('/vouchers', VoucherList::class)->name('vouchers.index');
    Route::livewire('/vouchers/new/{type}', VoucherForm::class)->where('type', 'payment|receipt|contra|journal|opening')->name('vouchers.create');
    Route::livewire('/vouchers/{voucher}', VoucherShow::class)->whereNumber('voucher')->name('vouchers.show');
    Route::livewire('/vouchers/{editing}/edit', VoucherForm::class)->whereNumber('editing')->name('vouchers.edit');
    Route::livewire('/controls', BookControls::class)->name('controls');
    Route::livewire('/posting', AutomaticPosting::class)->name('posting');
    Route::livewire('/outstanding', OutstandingList::class)->name('outstanding.index');
    Route::livewire('/outstanding/{party}', PartyOutstanding::class)->whereNumber('party')->name('outstanding.show');
    Route::get('/outstanding/{party}/statement.pdf', CollectionLetterPdfController::class)->whereNumber('party')->middleware('throttle:30,1,statement-pdf')->name('outstanding.letter');
});

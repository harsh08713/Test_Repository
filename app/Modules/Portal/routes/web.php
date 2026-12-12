<?php

use App\Modules\Portal\Http\Controllers\PortalAccountController;
use App\Modules\Portal\Http\Controllers\PortalAuthController;
use App\Modules\Portal\Http\Controllers\PortalHomeController;
use App\Modules\Portal\Http\Controllers\PortalPasswordController;
use App\Modules\Portal\Http\Controllers\PortalQuotationController;
use App\Modules\Portal\Http\Controllers\PortalSalesController;
use App\Modules\Portal\Http\Controllers\PortalTicketController;
use App\Modules\Portal\Http\Livewire\PortalAccountList;
use App\Modules\Portal\Http\Livewire\PortalAccountShow;
use App\Modules\Portal\Http\Middleware\PortalAuthenticate;
use App\Modules\Portal\Http\Middleware\PortalGuest;
use Illuminate\Support\Facades\Route;

// ---- the customer portal: its own guard (`portal`), never the staff session ----------------------------------------------------------------------------
Route::prefix('portal')->name('portal.')->group(function () {
    Route::middleware(PortalGuest::class)->group(function () {
        Route::get('/login', [PortalAuthController::class, 'show'])->name('login');
        Route::post('/login', [PortalAuthController::class, 'login'])->middleware('throttle:30,1,portal-login')->name('login.attempt');
        Route::get('/invitation/{token}', [PortalPasswordController::class, 'invitation'])->middleware('throttle:30,1,portal-link')->name('invitation');
        Route::post('/invitation/{token}', [PortalPasswordController::class, 'accept'])->middleware('throttle:10,1,portal-accept')->name('invitation.accept');
        Route::get('/forgot', [PortalPasswordController::class, 'forgot'])->name('forgot');
        Route::post('/forgot', [PortalPasswordController::class, 'sendReset'])->middleware('throttle:5,10,portal-forgot')->name('forgot.send');
        Route::get('/reset/{token}', [PortalPasswordController::class, 'reset'])->middleware('throttle:30,1,portal-link')->name('reset');
        Route::post('/reset/{token}', [PortalPasswordController::class, 'saveReset'])->middleware('throttle:10,1,portal-accept')->name('reset.save');
    });

    Route::middleware(PortalAuthenticate::class)->group(function () {
        Route::post('/logout', [PortalAuthController::class, 'logout'])->name('logout');
        Route::get('/', PortalHomeController::class)->name('home');

        Route::get('/quotations', [PortalQuotationController::class, 'index'])->name('quotations.index');
        Route::get('/quotations/{quotation}', [PortalQuotationController::class, 'show'])->whereNumber('quotation')->name('quotations.show');
        Route::get('/quotations/{quotation}/pdf', [PortalQuotationController::class, 'pdf'])->whereNumber('quotation')->middleware('throttle:portal-download')->name('quotations.pdf');
        Route::post('/quotations/{quotation}/accept', [PortalQuotationController::class, 'accept'])->whereNumber('quotation')->middleware('throttle:portal-write')->name('quotations.accept');
        Route::post('/quotations/{quotation}/decline', [PortalQuotationController::class, 'decline'])->whereNumber('quotation')->middleware('throttle:portal-write')->name('quotations.decline');

        Route::get('/orders', [PortalSalesController::class, 'orders'])->name('orders.index');
        Route::get('/orders/{order}', [PortalSalesController::class, 'order'])->whereNumber('order')->name('orders.show');
        Route::get('/orders/{order}/pdf', [PortalSalesController::class, 'orderPdf'])->whereNumber('order')->middleware('throttle:portal-download')->name('orders.pdf');
        Route::get('/invoices', [PortalSalesController::class, 'invoices'])->name('invoices.index');
        Route::get('/invoices/{invoice}', [PortalSalesController::class, 'invoice'])->whereNumber('invoice')->name('invoices.show');
        Route::get('/invoices/{invoice}/pdf', [PortalSalesController::class, 'invoicePdf'])->whereNumber('invoice')->middleware('throttle:portal-download')->name('invoices.pdf');

        Route::get('/tickets', [PortalTicketController::class, 'index'])->name('tickets.index');
        Route::get('/tickets/new', [PortalTicketController::class, 'create'])->name('tickets.create');
        Route::post('/tickets', [PortalTicketController::class, 'store'])->middleware('throttle:portal-write')->name('tickets.store');
        Route::get('/tickets/{ticket}', [PortalTicketController::class, 'show'])->whereNumber('ticket')->name('tickets.show');
        Route::post('/tickets/{ticket}/reply', [PortalTicketController::class, 'reply'])->whereNumber('ticket')->middleware('throttle:portal-write')->name('tickets.reply');

        Route::get('/account', [PortalAccountController::class, 'show'])->name('account');
        Route::post('/account/preference', [PortalAccountController::class, 'preference'])->middleware('throttle:portal-write')->name('account.preference');
        Route::post('/account/password', [PortalAccountController::class, 'password'])->middleware('throttle:portal-password')->name('account.password');
    });
});

// ---- staff: the customers' portal accounts -------------------------------------------------------------------------------------------------------------
Route::middleware('auth')->prefix('crm/portal-accounts')->name('portal-accounts.')->group(function () {
    Route::livewire('/', PortalAccountList::class)->name('index');
    Route::livewire('/{account}', PortalAccountShow::class)->whereNumber('account')->name('show');
});

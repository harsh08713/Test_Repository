<?php

use App\Modules\Support\Http\Livewire\TicketCategoryList;
use App\Modules\Support\Http\Livewire\TicketForm;
use App\Modules\Support\Http\Livewire\TicketList;
use App\Modules\Support\Http\Livewire\TicketShow;
use Illuminate\Support\Facades\Route;

// Fixed paths ("create", "categories") come before {ticket}; an edit parameter is not named like a form property.
Route::middleware('auth')->prefix('support')->name('support.')->group(function () {
    Route::livewire('/tickets', TicketList::class)->name('tickets.index');
    Route::livewire('/tickets/create', TicketForm::class)->name('tickets.create');
    Route::livewire('/tickets/{ticket}', TicketShow::class)->whereNumber('ticket')->name('tickets.show');
    Route::livewire('/tickets/{editing}/edit', TicketForm::class)->whereNumber('editing')->name('tickets.edit');
    Route::livewire('/categories', TicketCategoryList::class)->name('categories');
});

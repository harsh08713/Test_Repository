<?php

namespace App\Modules\Support;

use App\Modules\Support\Models\Ticket;
use App\Modules\Support\Models\TicketCategory;
use App\Modules\Support\Models\TicketHistory;
use App\Modules\Support\Models\TicketNote;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/** Support tickets (T1, brief §6.10): what customers report, who has it, where it stands, the conversation and the service levels it is held to. */
class SupportServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Relation::enforceMorphMap([
            'ticket' => Ticket::class,
            'ticket_category' => TicketCategory::class,
            'ticket_note' => TicketNote::class,
            'ticket_history' => TicketHistory::class,
        ]);

        Route::middleware('web')->group(__DIR__.'/routes/web.php');
    }
}

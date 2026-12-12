<?php

namespace App\Modules\Portal\Http\Controllers;

use App\Modules\Portal\Models\PortalUser;
use App\Modules\Portal\Services\PortalAccess;
use App\Modules\Sales\Enums\QuotationState;
use App\Modules\Sales\Enums\SalesOrderState;
use App\Modules\Support\Models\Ticket;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

/** The customer's home page: what waits for their answer, what is on order, the latest invoices and the tickets being dealt with. */
class PortalHomeController
{
    public function __invoke(Request $request, PortalAccess $access): View
    {
        $account = $request->user('portal');
        abort_unless($account instanceof PortalUser, 403);

        // a sent revision is always the latest one: making a new revision supersedes the one that was out
        $waiting = $access->quotations($account)->where('state', QuotationState::Sent->value);
        $tickets = $access->mayUseTickets($account) ? $access->tickets($account)->whereIn('state', Ticket::LIVE) : null;

        return view('portal.home', [
            'account' => $account,
            'customer' => $account->customer()->value('name'),
            'waitingCount' => (clone $waiting)->count(),
            'waiting' => $waiting->orderByDesc('sent_at')->limit(5)->get(),
            'openOrders' => $access->orders($account)->where('state', SalesOrderState::Open->value)->count(),
            'orders' => $access->orders($account)->orderByDesc('order_date')->orderByDesc('id')->limit(5)->get(),
            'invoices' => $access->invoices($account)->orderByDesc('invoice_date')->orderByDesc('id')->limit(5)->get(),
            'ticketCount' => $tickets === null ? null : (clone $tickets)->count(),
            'tickets' => $tickets?->orderByDesc('updated_at')->limit(5)->get(),
        ]);
    }
}

<?php

namespace App\Modules\Portal\Http\Controllers;

use App\Modules\CRM\Exceptions\FieldRuleException;
use App\Modules\Portal\Models\PortalUser;
use App\Modules\Portal\Services\PortalAccess;
use App\Modules\Portal\Services\PortalLog;
use App\Modules\Portal\Services\PortalNotifier;
use App\Modules\Support\Models\Ticket;
use App\Modules\Support\Models\TicketCategory;
use App\Modules\Support\Services\TicketService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * The customer's support tickets (when the company lets customers use them here, `portal.tickets`): theirs only, the conversation without internal notes,
 * raising a new one and writing on one that is still being dealt with. Writes go through `TicketService` — the customer's own methods.
 */
class PortalTicketController
{
    public function __construct(private readonly PortalAccess $access) {}

    public function index(Request $request): View
    {
        $account = $this->account($request);

        return view('portal.tickets', ['tickets' => $this->access->tickets($account)->with('category:id,name')->orderByDesc('updated_at')->orderByDesc('id')->paginate(20)]);
    }

    public function create(Request $request): View
    {
        $account = $this->account($request);

        return view('portal.ticket-new', [
            'categories' => TicketCategory::query()->where('status', 'active')->orderBy('name')->get(['id', 'name']),
            'orders' => $this->access->orders($account)->orderByDesc('order_date')->limit(50)->get(['id', 'so_number', 'order_date']),
            'invoices' => $this->access->invoices($account)->orderByDesc('invoice_date')->limit(50)->get(['id', 'invoice_number', 'invoice_date']),
            'preset' => ['sales_order_id' => $request->integer('order') ?: null, 'sales_invoice_id' => $request->integer('invoice') ?: null],
        ]);
    }

    public function store(Request $request, TicketService $tickets, PortalLog $log): RedirectResponse
    {
        $account = $this->account($request);

        try {
            $ticket = $tickets->raiseForCustomer($request->only('category_id', 'subject', 'description', 'sales_order_id', 'sales_invoice_id'), $account);
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors())->withInput();
        }

        $log->record($account, 'ticket_raised', $ticket, $ticket->ticket_number.': '.$ticket->subject);

        return redirect()->route('portal.tickets.show', $ticket->id)->with('status', "Thank you. Your ticket {$ticket->ticket_number} is with our support team.");
    }

    public function show(Request $request, int $ticket): View
    {
        $account = $this->account($request);
        $model = $this->access->ticket($account, $ticket);
        $model->load(['category:id,name']);

        return view('portal.ticket', [
            't' => $model,
            'notes' => $this->access->notes($model)->with('portalUser:id,name')->get(),
            'open' => in_array($model->state, Ticket::LIVE, true),
        ]);
    }

    public function reply(Request $request, int $ticket, TicketService $tickets, PortalLog $log, PortalNotifier $notifier): RedirectResponse
    {
        $account = $this->account($request);
        $model = $this->access->ticket($account, $ticket);
        $body = $request->input('body');

        try {
            $tickets->customerReply($model, is_string($body) ? $body : '', $account);
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors())->withInput();
        } catch (FieldRuleException $e) {
            return back()->withErrors(['portal' => $e->getMessage()]);
        }

        $log->record($account, 'ticket_reply', $model, $model->ticket_number);
        $notifier->ticketMessage($model->fresh() ?? $model, $account);

        return redirect()->route('portal.tickets.show', $model->id)->with('status', 'Your message is added to the ticket.');
    }

    private function account(Request $request): PortalUser
    {
        $account = $request->user('portal');
        abort_unless($account instanceof PortalUser, 403);
        abort_unless($this->access->mayUseTickets($account), 404);

        return $account;
    }
}

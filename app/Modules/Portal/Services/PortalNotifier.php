<?php

namespace App\Modules\Portal\Services;

use App\Models\User;
use App\Modules\CRM\Models\Lead;
use App\Modules\Portal\Models\PortalUser;
use App\Modules\Portal\Notifications\PortalActivityNotice;
use App\Modules\Sales\Models\Quotation;
use App\Modules\Shared\Models\Scopes\Tenancy;
use App\Modules\Support\Models\Ticket;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Tells staff what a customer did in the portal: the **owner of the lead** a quotation comes from when the customer answers it (the person who sees it —
 * `QuotationAccess`), the **ticket's owner** when the customer writes on a ticket. A ticket the customer raises waits in the queue like any other (its SLA
 * clock is the alarm). A notice that cannot be sent is logged; it never undoes what the customer did.
 */
final class PortalNotifier
{
    public function quotationAnswered(Quotation $quotation, PortalUser $customer, bool $accepted): void
    {
        $ownerId = Lead::withoutGlobalScopes(Tenancy::SCOPES)->whereKey($quotation->lead_id)->value('assigned_to');
        $verb = $accepted ? 'accepted' : 'declined';

        $this->tell($ownerId === null ? null : (int) $ownerId, new PortalActivityNotice(
            'portal_quotation', "{$quotation->party_name} {$verb} quotation {$quotation->displayNumber()}",
            "{$customer->name} of {$quotation->party_name} {$verb} quotation {$quotation->displayNumber()} in the customer portal.",
            route('sales.quotations.show', $quotation->id, false),
        ));
    }

    public function ticketMessage(Ticket $ticket, PortalUser $customer): void
    {
        $this->tell($ticket->owner_id === null ? null : (int) $ticket->owner_id, new PortalActivityNotice(
            'portal_ticket', "{$ticket->party_name} wrote on ticket {$ticket->ticket_number}",
            "{$customer->name} of {$ticket->party_name} wrote on ticket {$ticket->ticket_number} ({$ticket->subject}) in the customer portal.",
            route('support.tickets.show', $ticket->id, false),
        ));
    }

    private function tell(?int $userId, PortalActivityNotice $notice): void
    {
        $user = $userId === null ? null : User::query()->where('is_active', true)->find($userId);

        if ($user === null) {
            return;
        }

        try {
            $user->notify($notice);
        } catch (Throwable $e) {
            Log::warning('A customer portal notice could not be sent.', ['user' => $user->id, 'kind' => $notice->kind, 'error' => $e::class]);
        }
    }
}

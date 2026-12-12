<?php

namespace App\Modules\Support\Policies;

use App\Models\User;
use App\Modules\Shared\Enums\PermissionAction;
use App\Modules\Shared\Policies\BaseDocumentPolicy;
use App\Modules\Support\Models\Ticket;
use Illuminate\Database\Eloquent\Model;

/**
 * Tickets: seeing one is `ticket.view` in the person's companies and branches (a support desk is shared by its branch). **Working** one — replying, moving it, resolving, closing, cancelling,
 * changing its details — is `ticket.edit` on a ticket that is still being dealt with and is unassigned, the person's own, or the person may assign (`ticket.assign`); an internal note needs
 * only `ticket.comment`. Giving it to somebody is `ticket.assign`. Opening a resolved one again is `ticket.edit`. Nothing is deleted.
 */
class TicketPolicy extends BaseDocumentPolicy
{
    protected function form(): string
    {
        return 'ticket';
    }

    public function update(User $user, Model $model): bool
    {
        return $model instanceof Ticket && $this->work($user, $model);
    }

    public function work(User $user, Ticket $ticket): bool
    {
        return $this->allows($user, PermissionAction::Edit) && $this->withinTenant($user, $ticket) && $ticket->isLive()
            && ($ticket->owner_id === null || (int) $ticket->owner_id === (int) $user->getKey() || $user->can('ticket.assign'));
    }

    /** Close a resolved ticket (the customer agreed, or it was left long enough). */
    public function close(User $user, Ticket $ticket): bool
    {
        return $this->allows($user, PermissionAction::Edit) && $this->withinTenant($user, $ticket) && $ticket->state === 'resolved'
            && ($ticket->owner_id === null || (int) $ticket->owner_id === (int) $user->getKey() || $user->can('ticket.assign'));
    }

    public function reopen(User $user, Ticket $ticket): bool
    {
        return $this->allows($user, PermissionAction::Edit) && $this->withinTenant($user, $ticket) && $ticket->state === 'resolved';
    }

    public function note(User $user, Ticket $ticket): bool
    {
        return $this->view($user, $ticket) && ! in_array($ticket->state, ['closed', 'cancelled'], true)
            && ($this->allows($user, PermissionAction::Comment) || $this->work($user, $ticket));
    }

    public function assign(User $user, Ticket $ticket): bool
    {
        return $user->can('ticket.assign') && $this->withinTenant($user, $ticket) && $ticket->isLive();
    }

    public function delete(User $user, Model $model): bool
    {
        return false;
    }

    public function viewAudit(User $user, Ticket $ticket): bool
    {
        return $user->can('ticket.view_audit') && $this->view($user, $ticket);
    }
}

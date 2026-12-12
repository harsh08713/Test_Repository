<?php

namespace App\Modules\Support\Services;

use App\Models\User;
use App\Modules\CRM\Exceptions\FieldRuleException;
use App\Modules\CRM\Models\Lead;
use App\Modules\Masters\Enums\LedgerType;
use App\Modules\Masters\Models\Ledger;
use App\Modules\Masters\Services\LedgerLookup;
use App\Modules\Portal\Models\PortalUser;
use App\Modules\Sales\Models\SalesInvoice;
use App\Modules\Sales\Models\SalesOrder;
use App\Modules\Shared\Enums\DocumentType;
use App\Modules\Shared\Models\Location;
use App\Modules\Shared\Models\Scopes\Tenancy;
use App\Modules\Shared\Services\NumberSeriesService;
use App\Modules\Shared\Tenancy\TenantContext;
use App\Modules\Support\Models\Ticket;
use App\Modules\Support\Models\TicketCategory;
use App\Modules\Support\Models\TicketHistory;
use App\Modules\Support\Models\TicketNote;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * The one door for support tickets (brief §6.10): **raise** one for an approved customer (numbered per branch, the number taken first), **change** its details, **assign** it (or **take** an
 * unassigned one), **move** it (open ⇄ being worked on ⇄ waiting for the customer), **reply** to the customer or add an **internal note**, **resolve** it (a resolution is required), **close**,
 * **reopen** or **cancel** it. Each call checks the ticket's policy for the actor itself, takes the ticket's row lock first, and writes every move of state and owner to `ticket_history`
 * (plus an audit entry). The first reply to the customer — or the resolution, if nobody replied — is the ticket's first response; the SLA engine reads these facts (`SlaSweep`).
 * Nothing is sent to the customer from here: a reply is marked for the customer and kept (a portal or e-mail would show it).
 */
final class TicketService
{
    public function __construct(private readonly TenantContext $tenant, private readonly NumberSeriesService $numbers, private readonly LedgerLookup $ledgers) {}

    /**
     * @param  array<string, mixed>  $input  location_id, customer_ledger_id, category_id, priority (blank: the category's), subject, description, contact_name, contact_phone, contact_email,
     *                                       sales_order_id, sales_invoice_id, lead_id (each optional, the customer's own), owner_id (optional: needs `ticket.assign`, else the ticket waits unassigned)
     *
     * @throws ValidationException|AuthorizationException
     */
    public function create(array $input, User $actor): Ticket
    {
        Gate::forUser($actor)->authorize('create', Ticket::class);
        $data = $this->validated($input, $actor, null);

        return DB::transaction(function () use ($data, $actor) {
            $number = $this->numbers->next(DocumentType::Ticket, $data['location_id'], now()->startOfDay());

            $ticket = new Ticket;
            $ticket->forceFill([
                'company_id' => (int) $this->tenant->activeCompanyId(), 'location_id' => $data['location_id'], 'ticket_number' => $number, 'state' => 'open',
                'created_by' => $actor->getKey(), 'updated_by' => $actor->getKey(),
            ] + $data['fields'])->save();

            $this->log($ticket, 'state', null, 'open', null, $actor);

            if ($ticket->owner_id !== null) {
                $this->log($ticket, 'owner', null, (string) $ticket->owner_id, null, $actor);
            }

            return $ticket->refresh();
        }, 3);
    }

    /**
     * @param  array<string, mixed>  $input  as for create, without location and owner
     *
     * @throws ValidationException|AuthorizationException|FieldRuleException
     */
    public function update(Ticket $ticket, array $input, User $actor): Ticket
    {
        return $this->locked($ticket, function (Ticket $fresh) use ($input, $actor) {
            Gate::forUser($actor)->authorize('work', $fresh);
            $data = $this->validated($input + ['location_id' => $fresh->location_id], $actor, $fresh);
            unset($data['fields']['owner_id']);

            $fresh->forceFill($data['fields'] + ['updated_by' => $actor->getKey()])->save();

            return $fresh;
        });
    }

    /**
     * Give the ticket to somebody who may work tickets in its branch (`ticket.assign`), or back to nobody (the queue).
     *
     * @throws ValidationException|AuthorizationException|FieldRuleException
     */
    public function assign(Ticket $ticket, ?int $ownerId, ?string $note, User $actor): Ticket
    {
        return $this->locked($ticket, function (Ticket $fresh) use ($ownerId, $note, $actor) {
            Gate::forUser($actor)->authorize('assign', $fresh);

            if ($ownerId !== null && ! $this->mayOwn($ownerId, $fresh)) {
                throw ValidationException::withMessages(['owner_id' => 'Choose someone who works tickets in this branch.']);
            }

            return $this->changeOwner($fresh, $ownerId, $note, $actor);
        });
    }

    /** Take an unassigned ticket for oneself. @throws AuthorizationException|FieldRuleException */
    public function take(Ticket $ticket, User $actor): Ticket
    {
        return $this->locked($ticket, function (Ticket $fresh) use ($actor) {
            Gate::forUser($actor)->authorize('work', $fresh);

            if ($fresh->owner_id !== null && (int) $fresh->owner_id !== (int) $actor->getKey()) {
                throw new FieldRuleException('Somebody already has this ticket.');
            }

            return $this->changeOwner($fresh, (int) $actor->getKey(), null, $actor);
        });
    }

    /** @throws AuthorizationException|FieldRuleException */
    public function move(Ticket $ticket, string $to, ?string $note, User $actor): Ticket
    {
        return $this->locked($ticket, function (Ticket $fresh) use ($to, $note, $actor) {
            Gate::forUser($actor)->authorize('work', $fresh);

            if (! in_array($to, Ticket::MOVES[$fresh->state] ?? [], true)) {
                throw new FieldRuleException('A ticket that is '.strtolower(Ticket::STATES[$fresh->state]).' cannot be moved to “'.(Ticket::STATES[$to] ?? $to).'”.');
            }

            return $this->changeState($fresh, $to, $this->optional($note), $actor);
        });
    }

    /**
     * A reply to the customer (`customer`, needs the right to work the ticket; the first one is the ticket's first response) or an internal note (`internal`, also `ticket.comment`).
     *
     * @throws ValidationException|AuthorizationException|FieldRuleException
     */
    public function reply(Ticket $ticket, string $body, string $visibility, User $actor): TicketNote
    {
        if (! array_key_exists($visibility, TicketNote::VISIBILITY)) {
            throw ValidationException::withMessages(['visibility' => 'Say whether it is a reply to the customer or an internal note.']);
        }

        $body = trim($body);

        if ($body === '' || mb_strlen($body) > 5000) {
            throw ValidationException::withMessages(['body' => 'Write the '.($visibility === 'customer' ? 'reply' : 'note').' (up to 5,000 characters).']);
        }

        return $this->locked($ticket, function (Ticket $fresh) use ($body, $visibility, $actor) {
            Gate::forUser($actor)->authorize($visibility === 'customer' ? 'work' : 'note', $fresh);

            $note = new TicketNote;
            $note->forceFill(['company_id' => $fresh->company_id, 'ticket_id' => $fresh->id, 'user_id' => $actor->getKey(), 'visibility' => $visibility, 'body' => $body, 'created_at' => now()])->save();

            if ($visibility === 'customer' && $fresh->first_responded_at === null) {
                $fresh->forceFill(['first_responded_at' => now(), 'updated_by' => $actor->getKey()])->save();
            } else {
                $fresh->touch();
            }

            return $note;
        });
    }

    // ---- the customer, through the portal ---------------------------------------------------------------------------------------

    /**
     * A ticket raised by the customer's own person in the customer portal: for their own customer (never chosen by the browser), at the branch that
     * serves their account, unassigned, at the category's usual priority. The order or invoice it is about must be one the portal shows them. The number is
     * taken first, as on the staff screen.
     *
     * @param  array<string, mixed>  $input  category_id, subject, description, sales_order_id, sales_invoice_id (each link optional)
     *
     * @throws ValidationException
     */
    public function raiseForCustomer(array $input, PortalUser $customer): Ticket
    {
        $errors = [];
        $category = is_numeric($input['category_id'] ?? null) ? TicketCategory::query()->where('status', 'active')->find((int) $input['category_id']) : null;
        $subject = trim((string) preg_replace('/\s+/u', ' ', (string) ($input['subject'] ?? '')));
        $description = trim((string) ($input['description'] ?? ''));

        if ($category === null) {
            $errors['category_id'] = 'Choose what it is about.';
        }

        if (mb_strlen($subject) < 3 || mb_strlen($subject) > 200) {
            $errors['subject'] = 'Give it a short title (3 to 200 characters).';
        }

        if (mb_strlen($description) < 10 || mb_strlen($description) > 10000) {
            $errors['description'] = 'Tell us what happened (at least 10 characters).';
        }

        $links = ['sales_order_id' => null, 'sales_invoice_id' => null];
        $own = [
            'sales_order_id' => [SalesOrder::query()->where('approval_status', 'approved'), 'Choose one of your orders.'],
            'sales_invoice_id' => [SalesInvoice::query(), 'Choose one of your invoices.'],
        ];

        foreach ($own as $field => [$query, $message]) {
            if (! is_numeric($input[$field] ?? null)) {
                continue;
            }

            $id = $query->where('company_id', $customer->company_id)->where('customer_ledger_id', $customer->customer_ledger_id)->whereKey((int) $input[$field])->value('id');
            $id === null ? $errors[$field] = $message : $links[$field] = (int) $id;
        }

        $ledger = Ledger::withoutGlobalScopes(Tenancy::SCOPES)->where('company_id', $customer->company_id)->find($customer->customer_ledger_id);

        if ($errors !== [] || $category === null || $ledger === null) {
            throw ValidationException::withMessages($errors);
        }

        return DB::transaction(function () use ($customer, $category, $subject, $description, $links, $ledger) {
            $number = $this->numbers->next(DocumentType::Ticket, (int) $customer->location_id, now()->startOfDay());

            $ticket = new Ticket;
            $ticket->forceFill([
                'company_id' => (int) $customer->company_id, 'location_id' => (int) $customer->location_id, 'ticket_number' => $number, 'state' => 'open',
                'customer_ledger_id' => $ledger->id, 'party_name' => $ledger->name, 'category_id' => $category->id, 'priority' => $category->default_priority,
                'subject' => $subject, 'description' => $description, 'contact_name' => $customer->name, 'contact_phone' => $customer->mobile ?? $ledger->phone,
                'contact_email' => $customer->email, 'owner_id' => null, ...$links,
            ])->save();

            $this->log($ticket, 'state', null, 'open', 'Raised by the customer through the portal', null, $customer);

            return $ticket->refresh();
        }, 3);
    }

    /**
     * The customer writes on their ticket through the portal. It is visible to the customer (and to staff, marked as the customer's), it is **not** a first
     * response, and a ticket that was waiting for the customer goes back to being worked on (or to the queue when nobody has it). A resolved, closed or
     * cancelled ticket takes no more from the customer: they raise a new one.
     *
     * @throws ValidationException|FieldRuleException
     */
    public function customerReply(Ticket $ticket, string $body, PortalUser $customer): TicketNote
    {
        $body = trim($body);

        if ($body === '' || mb_strlen($body) > 5000) {
            throw ValidationException::withMessages(['body' => 'Write your message (up to 5,000 characters).']);
        }

        return $this->locked($ticket, function (Ticket $fresh) use ($body, $customer) {
            if ((int) $fresh->company_id !== (int) $customer->company_id || (int) $fresh->customer_ledger_id !== (int) $customer->customer_ledger_id) {
                throw new FieldRuleException('This ticket is not yours.');
            }

            if (! in_array($fresh->state, Ticket::LIVE, true)) {
                throw new FieldRuleException('This ticket is '.strtolower(Ticket::STATES[$fresh->state] ?? $fresh->state).'. If the problem is back, please raise a new ticket.');
            }

            $note = new TicketNote;
            $note->forceFill(['company_id' => $fresh->company_id, 'ticket_id' => $fresh->id, 'user_id' => null, 'portal_user_id' => $customer->id, 'visibility' => 'customer', 'body' => $body, 'created_at' => now()])->save();

            if ($fresh->state === 'waiting_customer') {
                $to = $fresh->owner_id === null ? 'open' : 'in_progress';
                $fresh->forceFill(['state' => $to])->save();
                $this->log($fresh, 'state', 'waiting_customer', $to, 'The customer answered through the portal', null, $customer);
            } else {
                $fresh->touch();
            }

            return $note;
        });
    }

    /** @throws ValidationException|AuthorizationException|FieldRuleException */
    public function resolve(Ticket $ticket, string $resolution, User $actor): Ticket
    {
        $resolution = trim($resolution);

        if (mb_strlen($resolution) < 10 || mb_strlen($resolution) > 5000) {
            throw ValidationException::withMessages(['resolution' => 'Say how it was resolved (at least 10 characters).']);
        }

        return $this->locked($ticket, function (Ticket $fresh) use ($resolution, $actor) {
            Gate::forUser($actor)->authorize('work', $fresh);

            $fresh->forceFill(['resolution' => $resolution, 'resolved_at' => now(), 'resolved_by' => $actor->getKey(), 'first_responded_at' => $fresh->first_responded_at ?? now()]);

            return $this->changeState($fresh, 'resolved', null, $actor);
        });
    }

    /** @throws AuthorizationException|FieldRuleException */
    public function close(Ticket $ticket, ?string $note, User $actor): Ticket
    {
        return $this->locked($ticket, function (Ticket $fresh) use ($note, $actor) {
            Gate::forUser($actor)->authorize('close', $fresh);
            $fresh->forceFill(['closed_at' => now()]);

            return $this->changeState($fresh, 'closed', $this->optional($note), $actor);
        });
    }

    /** Open a resolved ticket again: the customer says it is not resolved. @throws ValidationException|AuthorizationException|FieldRuleException */
    public function reopen(Ticket $ticket, string $reason, User $actor): Ticket
    {
        $reason = $this->reason($reason);

        return $this->locked($ticket, function (Ticket $fresh) use ($reason, $actor) {
            Gate::forUser($actor)->authorize('reopen', $fresh);
            $fresh->forceFill(['reopened_at' => now(), 'resolved_at' => null, 'resolved_by' => null]);

            return $this->changeState($fresh, 'open', $reason, $actor);
        });
    }

    /** @throws ValidationException|AuthorizationException|FieldRuleException */
    public function cancel(Ticket $ticket, string $reason, User $actor): Ticket
    {
        $reason = $this->reason($reason);

        return $this->locked($ticket, function (Ticket $fresh) use ($reason, $actor) {
            Gate::forUser($actor)->authorize('work', $fresh);
            $fresh->forceFill(['cancel_reason' => $reason]);

            return $this->changeState($fresh, 'cancelled', $reason, $actor);
        });
    }

    /** May this person be given tickets of this branch? An active member of the company who may work tickets there. */
    public function mayOwn(int $userId, Ticket $ticket): bool
    {
        $user = User::query()->where('is_active', true)->find($userId);

        if ($user === null || ! $user->can('ticket.edit') || ! $this->tenant->userCanAccessCompany($user, (int) $ticket->company_id)) {
            return false;
        }

        $reach = $this->tenant->accessibleLocationIdsFor($user, (int) $ticket->company_id);

        return $reach === null || in_array((int) $ticket->location_id, $reach, true);
    }

    // ---- inside ----------------------------------------------------------------------------------------------------------------

    /**
     * @template T
     *
     * @param  callable(Ticket): T  $work
     * @return T
     */
    private function locked(Ticket $ticket, callable $work): mixed
    {
        return DB::transaction(function () use ($ticket, $work) {
            $fresh = Ticket::query()->whereKey($ticket->getKey())->lockForUpdate()->first();

            if ($fresh === null) {
                throw new FieldRuleException('That ticket is not there any more.');
            }

            if (in_array($fresh->state, ['closed', 'cancelled'], true)) {
                throw new FieldRuleException('This ticket is '.strtolower(Ticket::STATES[$fresh->state]).'; it does not change any more.');
            }

            return $work($fresh);
        });
    }

    private function changeState(Ticket $ticket, string $to, ?string $note, User $actor): Ticket
    {
        $from = $ticket->state;
        $ticket->forceFill(['state' => $to, 'updated_by' => $actor->getKey()])->save();
        $this->log($ticket, 'state', $from, $to, $note, $actor);

        return $ticket->refresh();
    }

    private function changeOwner(Ticket $ticket, ?int $ownerId, ?string $note, User $actor): Ticket
    {
        $from = $ticket->owner_id;

        if ($from === $ownerId) {
            return $ticket;
        }

        $ticket->forceFill(['owner_id' => $ownerId, 'updated_by' => $actor->getKey()])->save();
        $this->log($ticket, 'owner', $from === null ? null : (string) $from, $ownerId === null ? null : (string) $ownerId, $this->optional($note), $actor);

        return $ticket->refresh();
    }

    private function log(Ticket $ticket, string $event, ?string $from, ?string $to, ?string $note, ?User $actor, ?PortalUser $customer = null): void
    {
        $row = new TicketHistory;
        $row->forceFill(['company_id' => $ticket->company_id, 'ticket_id' => $ticket->id, 'event' => $event, 'from_value' => $from, 'to_value' => $to, 'note' => $note,
            'user_id' => $actor?->getKey(), 'portal_user_id' => $customer?->getKey(), 'created_at' => now()])->save();

        activity('tickets')->causedBy($actor ?? $customer)->performedOn($ticket)->event($event === 'state' ? 'ticket_'.$to : 'ticket_assigned')
            ->withProperties(['from' => $from, 'to' => $to, 'note' => $note])->log($event === 'state' ? 'Ticket '.(Ticket::STATES[$to] ?? $to) : 'Ticket owner changed');
    }

    /** @throws ValidationException */
    private function reason(string $reason): string
    {
        $reason = trim((string) preg_replace('/\s+/u', ' ', $reason));

        if (mb_strlen($reason) < 3 || mb_strlen($reason) > 300) {
            throw ValidationException::withMessages(['reason' => 'Say why (3 to 300 characters).']);
        }

        return $reason;
    }

    private function optional(?string $note): ?string
    {
        $note = trim((string) preg_replace('/\s+/u', ' ', (string) $note));

        return $note === '' ? null : mb_substr($note, 0, 300);
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{location_id: int, fields: array<string, mixed>}
     *
     * @throws ValidationException
     */
    private function validated(array $input, User $actor, ?Ticket $editing): array
    {
        $errors = [];
        $companyId = (int) $this->tenant->activeCompanyId();
        $locationId = is_numeric($input['location_id'] ?? null) ? (int) $input['location_id'] : 0;
        $reach = $this->tenant->accessibleLocationIdsFor($actor, $companyId);

        if ($editing === null && (Location::query()->whereKey($locationId)->where('status', 'active')->doesntExist() || ($reach !== null && ! in_array($locationId, $reach, true)))) {
            $errors['location_id'] = 'Choose a branch you work in.';
        }

        $customer = is_numeric($input['customer_ledger_id'] ?? null) ? $this->ledgers->usable((int) $input['customer_ledger_id'], LedgerType::Customer) : null;

        if ($customer === null) {
            $errors['customer_ledger_id'] = 'Choose an approved, active customer.';
        }

        $category = is_numeric($input['category_id'] ?? null) ? TicketCategory::query()->where('status', 'active')->find((int) $input['category_id']) : null;

        if ($category === null) {
            $errors['category_id'] = 'Choose what the ticket is about.';
        }

        $priority = (string) ($input['priority'] ?? '');
        $priority = $priority === '' && $category !== null ? $category->default_priority : $priority;

        if (! array_key_exists($priority, Ticket::PRIORITIES)) {
            $errors['priority'] = 'Choose a priority.';
        }

        $subject = trim((string) preg_replace('/\s+/u', ' ', (string) ($input['subject'] ?? '')));
        $description = trim((string) ($input['description'] ?? ''));

        if (mb_strlen($subject) < 3 || mb_strlen($subject) > 200) {
            $errors['subject'] = 'Give the ticket a subject (3 to 200 characters).';
        }

        if ($description === '' || mb_strlen($description) > 10000) {
            $errors['description'] = 'Describe what the customer reported.';
        }

        $email = trim((string) ($input['contact_email'] ?? ''));
        $phone = trim((string) ($input['contact_phone'] ?? ''));

        if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $errors['contact_email'] = 'That is not an e-mail address.';
        }

        if ($phone !== '' && preg_match('/^\+?[0-9 ()-]{6,20}$/', $phone) !== 1) {
            $errors['contact_phone'] = 'That is not a phone number.';
        }

        $links = $customer === null ? ['sales_order_id' => null, 'sales_invoice_id' => null, 'lead_id' => null] : $this->links($input, $customer, $actor, $errors);

        $ownerId = is_numeric($input['owner_id'] ?? null) ? (int) $input['owner_id'] : null;

        if ($editing === null && $ownerId !== null && ! $actor->can('ticket.assign') && $ownerId !== (int) $actor->getKey()) {
            $errors['owner_id'] = 'Only someone who assigns tickets may give one to somebody else.';
        }

        if ($errors !== [] || $customer === null || $category === null) {
            throw ValidationException::withMessages($errors);
        }

        $fields = [
            'customer_ledger_id' => $customer->id, 'party_name' => $customer->name, 'category_id' => $category->id, 'priority' => $priority, 'subject' => $subject, 'description' => $description,
            'contact_name' => $this->optional((string) ($input['contact_name'] ?? '')), 'contact_phone' => $phone === '' ? $customer->phone : $phone, 'contact_email' => $email === '' ? $customer->email : $email,
            'owner_id' => $ownerId,
        ] + $links;

        if ($editing === null && $ownerId !== null) {
            $probe = new Ticket;
            $probe->forceFill(['company_id' => $companyId, 'location_id' => $locationId]);

            if (! $this->mayOwn($ownerId, $probe)) {
                throw ValidationException::withMessages(['owner_id' => 'Choose someone who works tickets in this branch.']);
            }
        }

        return ['location_id' => $editing === null ? $locationId : (int) $editing->location_id, 'fields' => $fields];
    }

    /**
     * The order, invoice and lead the ticket is about — each optional, each the customer's own and one the person may open.
     *
     * @param  array<string, mixed>  $input
     * @param  array<string, string>  $errors
     * @return array{sales_order_id: int|null, sales_invoice_id: int|null, lead_id: int|null}
     */
    private function links(array $input, Ledger $customer, User $actor, array &$errors): array
    {
        $out = ['sales_order_id' => null, 'sales_invoice_id' => null, 'lead_id' => null];
        $checks = [
            'sales_order_id' => [SalesOrder::class, 'That is not an order of this customer that you can open.'],
            'sales_invoice_id' => [SalesInvoice::class, 'That is not an invoice of this customer that you can open.'],
            'lead_id' => [Lead::class, 'That is not an enquiry of this customer that you can open.'],
        ];

        foreach ($checks as $field => [$class, $message]) {
            if (! is_numeric($input[$field] ?? null)) {
                continue;
            }

            $record = $class::query()->where('customer_ledger_id', $customer->id)->find((int) $input[$field]);

            if ($record === null || ! Gate::forUser($actor)->allows('view', $record)) {
                $errors[$field] = $message;

                continue;
            }

            $out[$field] = (int) $record->getKey();
        }

        return $out;
    }
}

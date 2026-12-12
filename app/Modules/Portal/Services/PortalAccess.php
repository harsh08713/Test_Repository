<?php

namespace App\Modules\Portal\Services;

use App\Modules\Delivery\Models\Shipment;
use App\Modules\Masters\Enums\LedgerType;
use App\Modules\Masters\Models\Ledger;
use App\Modules\Portal\Models\PortalUser;
use App\Modules\Sales\Enums\QuotationState;
use App\Modules\Sales\Enums\SalesOrderState;
use App\Modules\Sales\Models\Quotation;
use App\Modules\Sales\Models\SalesInvoice;
use App\Modules\Sales\Models\SalesOrder;
use App\Modules\Shared\Models\Company;
use App\Modules\Shared\Models\Scopes\Tenancy;
use App\Modules\Shared\Services\SettingsService;
use App\Modules\Support\Models\Ticket;
use App\Modules\Support\Models\TicketNote;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * "What may this customer see?" — the one answer for every portal page (brief §6.8: account-scoped access, nothing of other customers, no internal
 * notes). Every query is narrowed to the account's company **and** its customer ledger explicitly (on top of the tenant scope the portal middleware sets),
 * so another customer's id is simply not found (404). What a customer sees of each record:
 *  - **quotations**: every revision that was sent to them (`sent_at` set) — never a draft, never one made but not sent;
 *  - **orders**: approved ones (an order waiting for approval, rejected or still a draft is internal);
 *  - **invoices**: every invoice made for them (a cancelled one says so);
 *  - **tickets**: theirs, with only the notes marked for the customer — an internal note never leaves the staff screens.
 */
final class PortalAccess
{
    public function __construct(private readonly SettingsService $settings) {}

    /** Why this account may not use the portal now, or null when it may. Asked on every request, so revoking access works on the next click. */
    public function problem(PortalUser $account): ?string
    {
        if ($account->state === 'revoked') {
            return 'Your access to the portal has been withdrawn. Please contact us if you think this is a mistake.';
        }

        if ($account->state !== 'active' || $account->password === null) {
            return 'This account has not been set up yet: use the link in your invitation e-mail.';
        }

        $company = Company::withoutGlobalScopes(Tenancy::SCOPES)->whereKey($account->company_id)->first(['id', 'status']);

        if ($company === null || $company->status !== 'active' || ! $this->settings->get('portal.enabled', (int) $account->company_id)) {
            return 'The portal is not available at the moment.';
        }

        $customer = Ledger::withoutGlobalScopes(Tenancy::SCOPES)->where('company_id', $account->company_id)->whereKey($account->customer_ledger_id)
            ->where('ledger_type', LedgerType::Customer->value)->where('approval_status', 'approved')->where('status', 'active')->exists();

        return $customer ? null : 'Your customer account is not open for the portal at the moment. Please contact us.';
    }

    /** May the customer accept or decline a sent quotation here, or only read it? A company setting (the brief: "only if company workflow allows"). */
    public function mayAnswerQuotations(PortalUser $account): bool
    {
        return (bool) $this->settings->get('portal.quotation_answers', (int) $account->company_id);
    }

    public function mayUseTickets(PortalUser $account): bool
    {
        return (bool) $this->settings->get('portal.tickets', (int) $account->company_id);
    }

    /** @return Builder<Quotation> */
    public function quotations(PortalUser $account): Builder
    {
        return Quotation::query()->where('quotations.company_id', $account->company_id)->where('quotations.customer_ledger_id', $account->customer_ledger_id)
            ->whereNotNull('quotations.sent_at');
    }

    /** @return Builder<SalesOrder> */
    public function orders(PortalUser $account): Builder
    {
        return SalesOrder::query()->where('sales_orders.company_id', $account->company_id)->where('sales_orders.customer_ledger_id', $account->customer_ledger_id)
            ->where('sales_orders.approval_status', 'approved');
    }

    /** @return Builder<SalesInvoice> */
    public function invoices(PortalUser $account): Builder
    {
        return SalesInvoice::query()->where('sales_invoices.company_id', $account->company_id)->where('sales_invoices.customer_ledger_id', $account->customer_ledger_id);
    }

    /**
     * The shipments of one of the customer's invoices that have been booked (not cancelled), with their journey — the steps, their times and places. Never our
     * notes, the driver or the phone's position: the portal page shows only what this returns, and it returns only those columns.
     *
     * @return Collection<int, Shipment>
     */
    public function shipments(PortalUser $account, SalesInvoice $invoice): Collection
    {
        return Shipment::query()->where('shipments.company_id', $account->company_id)->where('shipments.customer_ledger_id', $account->customer_ledger_id)
            ->where('shipments.sales_invoice_id', $invoice->getKey())->where('shipments.status', '<>', 'cancelled')
            ->with(['carrier:id,name,tracking_url', 'events' => fn ($q) => $q->select(['id', 'shipment_id', 'status', 'occurred_at', 'location', 'received_by'])])
            ->orderBy('shipments.id')
            ->get(['id', 'company_id', 'shipment_number', 'carrier_id', 'tracking_number', 'packages', 'promised_by', 'status', 'status_at', 'dispatched_at', 'delivered_at', 'received_by', 'city', 'pin_code']);
    }

    /** @return Builder<Ticket> */
    public function tickets(PortalUser $account): Builder
    {
        return Ticket::query()->where('tickets.company_id', $account->company_id)->where('tickets.customer_ledger_id', $account->customer_ledger_id);
    }

    /**
     * What the customer may read on a ticket: replies marked for the customer, and what the customer's own people wrote. Never an internal note.
     *
     * @return Builder<TicketNote>
     */
    public function notes(Ticket $ticket): Builder
    {
        return TicketNote::query()->where('ticket_id', $ticket->id)->where('visibility', 'customer')->orderBy('created_at')->orderBy('id');
    }

    /** Where a quotation stands, in the customer's words. */
    public static function quotationLabel(Quotation $q): string
    {
        return match ($q->state) {
            QuotationState::Sent => $q->isPastValidity() ? 'Valid date passed' : 'Awaiting your answer',
            QuotationState::Accepted => 'Accepted',
            QuotationState::Declined => 'Declined',
            QuotationState::Expired => 'Expired',
            QuotationState::Superseded => 'Replaced by a newer revision',
            QuotationState::Cancelled => 'Withdrawn',
            QuotationState::Draft => 'Being prepared',
        };
    }

    public static function orderLabel(SalesOrder $o): string
    {
        return match ($o->state) {
            SalesOrderState::Open => 'Confirmed',
            SalesOrderState::Invoiced => 'Invoiced',
            SalesOrderState::Cancelled => 'Cancelled',
        };
    }

    public static function ticketLabel(Ticket $t): string
    {
        return $t->state === 'waiting_customer' ? 'Waiting for your answer' : (Ticket::STATES[$t->state] ?? $t->state);
    }

    public function quotation(PortalUser $account, int $id): Quotation
    {
        return $this->quotations($account)->whereKey($id)->firstOrFail();
    }

    public function order(PortalUser $account, int $id): SalesOrder
    {
        return $this->orders($account)->whereKey($id)->firstOrFail();
    }

    public function invoice(PortalUser $account, int $id): SalesInvoice
    {
        return $this->invoices($account)->whereKey($id)->firstOrFail();
    }

    public function ticket(PortalUser $account, int $id): Ticket
    {
        return $this->tickets($account)->whereKey($id)->firstOrFail();
    }
}

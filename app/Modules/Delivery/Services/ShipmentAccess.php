<?php

namespace App\Modules\Delivery\Services;

use App\Models\User;
use App\Modules\Delivery\Models\Shipment;
use App\Modules\Sales\Models\SalesInvoice;
use App\Modules\Sales\Services\SalesOrderAccess;
use Illuminate\Database\Eloquent\Builder;

/**
 * Whose shipments a person sees — the one place it is decided (the list, the page, the reports, the API, the Today tile and documents on a shipment all ask it).
 * Within the branches the person works in (the tenant scopes):
 *
 *  - **`shipment.view_all`** (dispatch, stores, accounts): every shipment;
 *  - **`shipment.view`**: the shipments of invoices the person may see (SalesOrderAccess — a salesperson their own customers', a manager their teams');
 *  - **`shipment.deliver`** (our own delivery staff): the shipments assigned to them.
 *
 * Never a role name, never a copy of the invoice's salesperson on the shipment.
 */
final class ShipmentAccess
{
    public function __construct(private readonly SalesOrderAccess $sales) {}

    public function sees(User $user, Shipment $shipment): bool
    {
        if ($this->delivers($user, $shipment)) {
            return true;
        }

        if ($user->can('shipment.view_all')) {
            return true;
        }

        if (! $user->can('shipment.view')) {
            return false;
        }

        $invoice = SalesInvoice::query()->find($shipment->sales_invoice_id);   // the whole invoice: the rule reads its salesperson

        return $invoice !== null && $this->sales->seesInvoice($user, $invoice);
    }

    /** Is this the person's own delivery to make? */
    public function delivers(User $user, Shipment $shipment): bool
    {
        return $shipment->driver_user_id !== null && (int) $shipment->driver_user_id === (int) $user->getKey() && $user->can('shipment.deliver');
    }

    /** May this person send this invoice's goods (make a shipment of it)? */
    public function ships(User $user, SalesInvoice $invoice): bool
    {
        return $user->can('shipment.create') && ($user->can('shipment.view_all') || $this->sales->seesInvoice($user, $invoice));
    }

    /**
     * Limit a shipment query to what $user may see.
     *
     * @param  Builder<Shipment>  $query
     * @return Builder<Shipment>
     */
    public function restrict(Builder $query, User $user): Builder
    {
        if ($user->can('shipment.view_all')) {
            return $query;
        }

        $mine = $user->can('shipment.deliver');

        if (! $user->can('shipment.view')) {
            return $mine ? $query->where('shipments.driver_user_id', $user->getKey()) : $query->whereRaw('1 = 0');
        }

        return $query->where(function (Builder $q) use ($user, $mine) {
            $q->whereIn('shipments.sales_invoice_id', $this->sales->restrictInvoices(SalesInvoice::query(), $user)->select('sales_invoices.id'));

            if ($mine) {
                $q->orWhere('shipments.driver_user_id', $user->getKey());
            }
        });
    }

    /**
     * Invoices this person may make a shipment of: issued (not cancelled), at their branches, and — without `shipment.view_all` — ones they may see.
     *
     * @return Builder<SalesInvoice>
     */
    public function shippableInvoices(User $user): Builder
    {
        $query = SalesInvoice::query()->where('sales_invoices.status', SalesInvoice::ISSUED);

        return $user->can('shipment.view_all') ? $query : $this->sales->restrictInvoices($query, $user);
    }
}

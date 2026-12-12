<?php

namespace App\Modules\Documents\Services;

use App\Models\User;
use App\Modules\CRM\Services\DealAccess;
use App\Modules\CRM\Services\LeadAccess;
use App\Modules\Delivery\Services\ShipmentAccess;
use App\Modules\Sales\Services\SalesOrderAccess;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;

/**
 * The records a document can be kept on: what each is called, where its page is, and — for the documents list — which of them a person may see. A new kind of record is one line here and
 * the panel on its page. A record whose policy is the plain one (`{form}.view` + the person's companies and branches) needs nothing more: its branch-scoped model is the restriction. A record
 * with its own reach (leads, deals, orders, invoices) restricts through its own access class — never a second copy of the rule.
 */
final class DocumentSubjects
{
    /**
     * `restrict` takes the record's query and the person and returns it narrowed (each access class types its own builder).
     *
     * @return array<string, array{label: string, form: string, route: string, name: Closure(Model): string, restrict?: Closure}>
     */
    public function all(): array
    {
        $attr = fn (string ...$keys): Closure => fn (Model $m): string => trim(implode(' ', array_map(fn (string $k) => (string) $m->getAttribute($k), $keys)));

        return [
            'ledger' => ['label' => 'Ledger', 'form' => 'ledger', 'route' => 'masters.ledgers.show', 'name' => $attr('name')],
            'item' => ['label' => 'Item', 'form' => 'item', 'route' => 'masters.items.show', 'name' => $attr('code', 'name')],
            'lead' => ['label' => 'Lead', 'form' => 'lead', 'route' => 'crm.leads.show', 'name' => $attr('lead_number', 'name'),
                'restrict' => fn (Builder $q, User $u) => app(LeadAccess::class)->restrict($q, $u)],
            'deal' => ['label' => 'Deal', 'form' => 'deal', 'route' => 'crm.deals.show', 'name' => $attr('deal_number'),
                'restrict' => fn (Builder $q, User $u) => app(DealAccess::class)->restrict($q, $u)],
            'sales_order' => ['label' => 'Sales order', 'form' => 'sales_order', 'route' => 'sales.orders.show', 'name' => $attr('so_number'),
                'restrict' => fn (Builder $q, User $u) => app(SalesOrderAccess::class)->restrict($q, $u)],
            'sales_invoice' => ['label' => 'Sales invoice', 'form' => 'sales_invoice', 'route' => 'sales.invoices.show', 'name' => $attr('invoice_number'),
                'restrict' => fn (Builder $q, User $u) => app(SalesOrderAccess::class)->restrictInvoices($q, $u)],
            'shipment' => ['label' => 'Shipment', 'form' => 'shipment', 'route' => 'delivery.shipments.show', 'name' => $attr('shipment_number'),
                'restrict' => fn (Builder $q, User $u) => app(ShipmentAccess::class)->restrict($q, $u)],
            'purchase_order' => ['label' => 'Purchase order', 'form' => 'purchase_order', 'route' => 'procurement.orders.show', 'name' => $attr('po_number')],
            'grn' => ['label' => 'Goods receipt', 'form' => 'grn', 'route' => 'procurement.grns.show', 'name' => $attr('grn_number')],
            'stock_count' => ['label' => 'Stock count', 'form' => 'stock_count', 'route' => 'inventory.counts.show', 'name' => $attr('count_number')],
            'inspection' => ['label' => 'Inspection', 'form' => 'inspection', 'route' => 'quality.inspections.show', 'name' => $attr('inspection_number')],
            'non_conformance' => ['label' => 'Non-conformance', 'form' => 'non_conformance', 'route' => 'quality.ncrs.show', 'name' => $attr('ncr_number')],
            'bom' => ['label' => 'Bill of materials', 'form' => 'bom', 'route' => 'production.boms.show', 'name' => $attr('code')],
            'job_work_order' => ['label' => 'Job work order', 'form' => 'job_work', 'route' => 'job-work.show', 'name' => $attr('order_number')],
            'asset' => ['label' => 'Asset', 'form' => 'asset', 'route' => 'maintenance.assets.show', 'name' => $attr('code', 'name')],
            'maintenance_order' => ['label' => 'Work order', 'form' => 'maintenance_order', 'route' => 'maintenance.orders.show', 'name' => $attr('order_number')],
            'loss_incident' => ['label' => 'Loss incident', 'form' => 'loss_incident', 'route' => 'loss.incidents.show', 'name' => $attr('incident_number')],
            'ticket' => ['label' => 'Support ticket', 'form' => 'ticket', 'route' => 'support.tickets.show', 'name' => $attr('ticket_number')],
            'tender' => ['label' => 'Tender', 'form' => 'tender', 'route' => 'tenders.show', 'name' => $attr('tender_number')],
            'installed_machine' => ['label' => 'Installed machine', 'form' => 'installed_machine', 'route' => 'installed-base.machines.show', 'name' => $attr('description', 'serial_no')],
            'upgrade_offer' => ['label' => 'Upgrade offer', 'form' => 'upgrade_offer', 'route' => 'installed-base.offers.show', 'name' => $attr('offer_number')],
        ];
    }

    public function supports(string $type): bool
    {
        return array_key_exists($type, $this->all()) && Relation::getMorphedModel($type) !== null;
    }

    /** @return class-string<Model>|null */
    public function modelClass(string $type): ?string
    {
        if (! array_key_exists($type, $this->all())) {
            return null;
        }

        $class = Relation::getMorphedModel($type);

        return $class !== null && is_subclass_of($class, Model::class) ? $class : null;
    }

    public function label(string $type): string
    {
        return $this->all()[$type]['label'] ?? $type;
    }

    public function name(Model $record): string
    {
        $entry = $this->all()[$record->getMorphClass()] ?? null;

        return $entry === null ? '#'.$record->getKey() : $entry['name']($record);
    }

    public function url(Model $record): ?string
    {
        $entry = $this->all()[$record->getMorphClass()] ?? null;

        return $entry === null ? null : route($entry['route'], $record->getKey());
    }

    /**
     * The ids of the records of one kind this person may see, as a subquery — through the record's own access class where it has one, else its company- and branch-scoped model plus the
     * form's view right. It may be narrower than the record's page (a lead seen only through a planned follow-up is not listed), never wider: the list also asks each row's policy.
     *
     * @return Builder<Model>|null null when the person may see none of them
     */
    public function visibleIds(string $type, User $user): ?Builder
    {
        $entry = $this->all()[$type] ?? null;
        $class = $this->modelClass($type);

        if ($entry === null || $class === null || ! $user->can($entry['form'].'.view')) {
            return null;
        }

        $query = $class::query();

        if (isset($entry['restrict'])) {
            $narrowed = $entry['restrict']($query, $user);

            if (! $narrowed instanceof Builder) {
                return null;   // a restriction that answers nothing usable shows nothing
            }

            $query = $narrowed;
        }

        return $query->select($query->getModel()->getQualifiedKeyName());
    }
}

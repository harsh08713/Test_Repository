<?php

namespace App\Modules\Analytics\Services;

use App\Models\User;
use App\Modules\Calls\Models\PhoneCall;
use App\Modules\Calls\Services\CallAccess;
use App\Modules\Calls\Services\CallSettings;
use App\Modules\CRM\Enums\FollowupStatus;
use App\Modules\CRM\Models\Followup;
use App\Modules\CRM\Services\FollowupAgenda;
use App\Modules\Delivery\Models\Shipment;
use App\Modules\Delivery\Services\ShipmentAccess;
use App\Modules\InstalledBase\Models\InstalledMachine;
use App\Modules\InstalledBase\Models\UpgradeOffer;
use App\Modules\Inventory\Models\Batch;
use App\Modules\Inventory\Services\ExpiryWatch;
use App\Modules\JobWork\Models\JobWorkOrder;
use App\Modules\Loss\Models\RadarFinding;
use App\Modules\Maintenance\Models\MaintenanceOrder;
use App\Modules\Procurement\Models\PurchaseOrder;
use App\Modules\Procurement\Models\PurchaseRequisition;
use App\Modules\Procurement\Models\Rfq;
use App\Modules\Procurement\Services\ReorderSuggestions;
use App\Modules\Production\Models\ProductionOrder;
use App\Modules\Quality\Models\Inspection;
use App\Modules\Shared\Models\Approval;
use App\Modules\Shared\Models\Location;
use App\Modules\Shared\Services\ApprovalService;
use App\Modules\Shared\Services\SettingsService;
use App\Modules\Shared\Tenancy\TenantContext;
use App\Modules\Support\Models\Ticket;
use App\Modules\Tenders\Models\Tender;
use App\Modules\Workspace\Models\Task;
use App\Modules\Workspace\Services\TaskAccess;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * "Today": one tile for each kind of work that is late or waiting, across the modules, for the person looking. A tile is there only when the person may open the list it
 * links to (that list's own permission or policy), and its number is the number of rows that list shows behind the link: each count uses the **same rule** as the list's
 * filter (`scopeLate`, the batch scopes with `ExpiryWatch::windowDays`, the follow-up and task tabs, the ticket queue), never a second copy of it. Read-only.
 */
final class TodayBoard
{
    public function __construct(
        private readonly ApprovalService $approvals,
        private readonly ExpiryWatch $expiry,
        private readonly ReorderSuggestions $reorder,
        private readonly FollowupAgenda $agenda,
        private readonly TaskAccess $tasks,
        private readonly TenantContext $tenant,
        private readonly CallAccess $calls,
        private readonly CallSettings $callSettings,
        private readonly ShipmentAccess $shipments,
    ) {}

    /**
     * @return list<array{key: string, label: string, count: int, tone: string, url: string, hint: string|null}> tone: danger (late) | warn (soon / waiting) | info
     */
    public function tiles(User $user, ?CarbonInterface $today = null): array
    {
        $today = ($today ?? now())->copy()->startOfDay();
        $tiles = [];
        $add = function (string $key, string $label, int $count, string $tone, string $url, ?string $hint = null) use (&$tiles): void {
            $tiles[] = ['key' => $key, 'label' => $label, 'count' => $count, 'tone' => $tone, 'url' => $url, 'hint' => $hint];
        };

        $pending = $this->approvals->pendingFor($user);
        $add('approvals', 'Waiting for your approval', $pending->count(), 'info', route('approvals.index'), $this->approvalHint($pending));

        if ($user->can('viewAny', ProductionOrder::class)) {
            $add('production_late', 'Production orders past their planned end', ProductionOrder::query()->late($today)->count(), 'danger', route('production.orders.index', ['state' => 'late']));
        }

        if ($user->can('viewAny', MaintenanceOrder::class)) {
            $add('maintenance_late', 'Maintenance work orders past due', MaintenanceOrder::query()->late($today)->count(), 'danger', route('maintenance.orders.index', ['state' => 'late']));
        }

        if ($user->can('viewAny', JobWorkOrder::class)) {
            $add('job_work_late', 'Job work past its expected return', JobWorkOrder::query()->late($today)->count(), 'danger', route('job-work.index', ['state' => 'late']));
        }

        if ($user->can('viewAny', PurchaseOrder::class)) {
            [$lines, $orders] = $this->overdueInward($today);
            $add('inward_late', 'Supplier deliveries overdue', $lines, 'danger', route('procurement.dashboard').'#overdue', $lines > 0 ? $orders.' '.($orders === 1 ? 'order' : 'orders') : null);
            $add('reorder', 'Items to reorder', $this->reorderCount(), 'warn', route('procurement.reorder'));
        }

        // the buyer's queues: the same scopes as the lists' "to order" and "ready to decide" filters
        if ($user->can('viewAny', PurchaseRequisition::class) && $user->can('purchase_order.create')) {
            $add('requisitions_to_order', 'Requisitions to order', PurchaseRequisition::query()->toOrder()->count(), 'warn', route('procurement.requisitions.index', ['status' => 'to_order']));
        }

        if ($user->can('viewAny', Rfq::class) && $user->can('rfq.award')) {
            $add('rfqs_to_decide', 'Supplier quotations to decide', Rfq::query()->toDecide($today)->count(), 'warn', route('procurement.rfqs.index', ['state' => 'to_decide']));
        }

        // deliveries: what the person may see that is past its promised date (the list's "Late" filter); and a delivery person's own still to make
        if ($user->can('viewAny', Shipment::class)) {
            $add('deliveries_late', 'Deliveries past their promised date', $this->shipments->restrict(Shipment::query(), $user)->late($today)->count(), 'danger', route('delivery.shipments.index', ['status' => 'late']));
        }

        // tenders (HC1): bids still to go in that close within a week, and EMD to claim back from tenders that are over (the list's own filters)
        if ($user->can('viewAny', Tender::class)) {
            $add('tenders_due', 'Tender bids closing within 7 days', Tender::query()->dueSoon($today)->count(), 'warn', route('tenders.index', ['show' => 'due_soon']));
        }

        if ($user->can('viewAny', Tender::class) && $user->can('tender.edit')) {
            $add('emd_to_claim', 'EMD to claim back', Tender::query()->emdToClaim()->count(), 'warn', route('tenders.index', ['show' => 'emd_claim']));
        }

        // the installed base (HC2): machines whose warranty or CMC ends soon (the moment to renew or offer a new one), and old machines bought back still to collect
        if ($user->can('viewAny', InstalledMachine::class)) {
            $days = (int) app(SettingsService::class)->get('installed_base.cover_notice_days');
            $add('cover_ending', "Machines whose warranty or CMC ends within {$days} days", InstalledMachine::query()->coverEnding($today, $days)->count(), 'warn', route('installed-base.machines.index', ['show' => 'cover_ending']));
        }

        if ($user->can('viewAny', UpgradeOffer::class) && $user->can('upgrade_offer.edit')) {
            $add('buybacks_to_collect', 'Bought-back machines to collect', UpgradeOffer::query()->toCollect()->count(), 'warn', route('installed-base.offers.index', ['show' => 'to_collect']));
        }

        if ($user->can('shipment.deliver')) {
            $add('my_deliveries', 'Your deliveries to make', Shipment::query()->where('driver_user_id', $user->getKey())->whereIn('status', Shipment::ON_THE_WAY)->count(), 'warn', route('delivery.mine'));
        }

        if ($user->can('viewAny', Batch::class)) {
            $days = $this->expiry->windowDays();
            $add('expiring', "Batches expiring within {$days} days", Batch::query()->inStock()->expiringWithin($today, $days)->count(), 'warn', route('inventory.batches', ['show' => 'expiring']));
            $add('expired', 'Expired batches still in stock', Batch::query()->inStock()->expired($today)->count(), 'danger', route('inventory.batches', ['show' => 'expired']));
        }

        if ($user->can('viewAny', Inspection::class)) {
            $add('inspections_failed', 'Failed inspections waiting for a decision', Inspection::query()->where('state', 'failed')->count(), 'danger', route('quality.inspections.index', ['state' => 'failed']));
        }

        if ($user->can('viewAny', Followup::class)) {
            $overdue = $this->agenda->query($user)->where('status', FollowupStatus::Pending->value)->where('scheduled_at', '<', now())->count();
            $add('followups_late', 'Follow-ups overdue', $overdue, 'danger', route('crm.followups.index', ['show' => 'overdue']));
        }

        if ($user->can('viewAny', PhoneCall::class)) {
            $missed = $this->calls->restrict(PhoneCall::query(), $user)->toReturn(now(), $this->callSettings->windowDays())->count();
            $add('calls_to_return', 'Missed calls to call back', $missed, 'danger', route('calls.index', ['show' => 'to_return']));
        }

        if ($user->can('viewAny', Task::class)) {
            $mine = $this->tasks->restrict(Task::query(), $user)->where('tasks.assigned_to', $user->getKey())->whereIn('tasks.status', ['open', 'in_progress'])->where('tasks.due_at', '<', now())->count();
            $add('tasks_late', 'Your tasks overdue', $mine, 'danger', route('workspace.tasks.index', ['show' => 'mine', 'state' => 'overdue']));
        }

        if ($user->can('viewAny', Ticket::class)) {
            $add('tickets_queue', 'Support tickets nobody has taken', Ticket::query()->whereNull('owner_id')->whereIn('state', Ticket::LIVE)->count(), 'warn', route('support.tickets.index', ['show' => 'queue']));
        }

        if ($user->can('radar_finding.view')) {
            $add('radar', 'Leakage findings to review', RadarFinding::query()->where('state', 'open')->count(), 'warn', route('loss.radar'));
        }

        return $tiles;
    }

    /**
     * Supplier lines past their expected date and the orders they are on (`ReorderSuggestions::openLines`, the person's branches).
     *
     * @return array{0: int, 1: int}
     */
    public function overdueInward(CarbonInterface $today): array
    {
        $company = $this->tenant->activeCompanyId();

        if ($company === null) {
            return [0, 0];
        }

        $late = array_filter($this->reorder->openLines($company, $this->branches()), fn (array $l): bool => $l['expected_date'] !== null && $l['expected_date'] < $today->toDateString());

        return [count($late), count(array_unique(array_column($late, 'purchase_order_id')))];
    }

    private function reorderCount(): int
    {
        $company = $this->tenant->activeCompanyId();

        if ($company === null) {
            return 0;
        }

        $branches = $this->branches();

        return count(array_filter($this->reorder->forCompany($company), fn (array $r): bool => in_array($r['location_id'], $branches, true)));
    }

    /** @return list<int> */
    private function branches(): array
    {
        return array_map('intval', Location::query()->pluck('id')->all());
    }

    /**
     * "2 quotations · 1 purchase order": what the person's approval queue holds.
     *
     * @param  Collection<int, Approval>  $pending
     */
    private function approvalHint(Collection $pending): ?string
    {
        if ($pending->isEmpty()) {
            return null;
        }

        return $pending->groupBy(fn (Approval $a): string => $a->document_type->label())
            ->map(fn ($group, string $label): string => $group->count().' × '.$label)
            ->sortDesc()->take(3)->implode(' · ');
    }
}

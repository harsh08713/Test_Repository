<?php

namespace App\Modules\Inventory\Services;

use App\Models\User;
use App\Modules\Inventory\Models\Batch;
use App\Modules\Inventory\Models\StockBalance;
use App\Modules\Inventory\Models\StockMovement;
use App\Modules\Masters\Models\Item;
use App\Modules\Procurement\Services\ReorderSuggestions;
use App\Modules\Shared\Models\Location;
use App\Modules\Shared\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * The inventory dashboard: stock value and what needs attention (to reorder, out of stock, expiring), movement, ABC and fast/slow/non-moving classes, expiry, branches, age
 * and the most valuable items. It writes nothing and owns no rule: every figure comes from the service that works it out for the screens — `StockClassification`, `StockAging`,
 * `ReorderSuggestions`, `StockQuery::expiryExposure`, the batch scopes with `ExpiryWatch::windowDays` — and is read through the branch scope (or the branches the person
 * works in, where a service reads the tables directly).
 */
final class InventoryDashboard
{
    /** Days of stock movement drawn. */
    public const MOVEMENT_DAYS = 30;

    /** @var array<string, string> expiry buckets of batches in stock */
    public const EXPIRY_BUCKETS = ['expired' => 'Expired', 'd30' => 'Within 30 days', 'd60' => '31–60 days', 'd90' => '61–90 days', 'later' => 'Over 90 days', 'none' => 'No expiry date'];

    public function __construct(
        private readonly StockClassification $classes,
        private readonly StockAging $aging,
        private readonly StockQuery $stock,
        private readonly ReorderSuggestions $reorder,
        private readonly ExpiryWatch $expiry,
        private readonly TenantContext $tenant,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function build(User $user, ?int $locationId = null, ?CarbonInterface $today = null): array
    {
        $today = CarbonImmutable::instance(($today ?? now())->copy()->startOfDay());
        $branches = $this->branches($locationId);
        $classified = $this->classes->classify($locationId, $today);
        $window = $this->expiry->windowDays();
        $reorder = $this->reorderRows($branches, $locationId);

        $balances = fn () => StockBalance::query()->where('stock_balances.quantity', '>', 0)->when($locationId !== null, fn ($q) => $q->where('stock_balances.location_id', $locationId));

        return [
            'cards' => [
                'value' => bcadd((string) $balances()->sum('stock_balances.value'), '0', 2),
                'items' => count($classified),
                'to_reorder' => count($reorder),
                'out_of_stock' => $this->outOfStock($branches),
                'expiring' => Batch::query()->inStock($locationId)->expiringWithin($today, $window)->count(),
                'expired' => Batch::query()->inStock($locationId)->expired($today)->count(),
                'exposure' => $this->stock->expiryExposure($window, $locationId, $today),
                'window_days' => $window,
            ],
            'movement' => $this->movement($locationId, $today),
            'classes' => StockClassification::summary($classified),
            'expiry' => $this->expiryBuckets($locationId, $today),
            'branches' => $this->byBranch($locationId),
            'aging' => $this->agingBuckets($locationId, $today),
            'top' => $this->topItems($classified),
            'reorder' => array_slice($reorder, 0, 8),
            'can_reorder' => $user->can('purchase_order.view'),
        ];
    }

    /** @return list<int> the branches the person works in (one, when asked for one of them) */
    private function branches(?int $locationId): array
    {
        $ids = array_map('intval', Location::query()->pluck('id')->all());

        return $locationId === null ? $ids : array_values(array_intersect($ids, [$locationId]));
    }

    /**
     * The reorder list (`ReorderSuggestions`) for the person's branches only.
     *
     * @param  list<int>  $branches
     * @return list<array<string, mixed>>
     */
    private function reorderRows(array $branches, ?int $locationId): array
    {
        $company = $this->tenant->activeCompanyId();

        if ($company === null || $branches === []) {
            return [];
        }

        return array_values(array_filter($this->reorder->forCompany($company, $locationId), fn (array $r): bool => in_array($r['location_id'], $branches, true)));
    }

    /**
     * Item × branch pairs with stock levels set (an approved, active item) and nothing on hand.
     *
     * @param  list<int>  $branches
     */
    private function outOfStock(array $branches): int
    {
        $company = $this->tenant->activeCompanyId();

        if ($company === null || $branches === []) {
            return 0;
        }

        return DB::table('item_location_parameters as p')->join('items as i', 'i.id', '=', 'p.item_id')
            ->where('p.company_id', $company)->whereIn('p.location_id', $branches)->whereNull('p.deleted_at')
            ->whereNull('i.deleted_at')->where('i.approval_status', 'approved')->where('i.status', 'active')
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('stock_balances as b')->whereColumn('b.company_id', 'p.company_id')->whereColumn('b.item_id', 'p.item_id')
                ->whereColumn('b.location_id', 'p.location_id')->where('b.quantity', '>', 0))
            ->count();
    }

    /**
     * Value that came in and went out each day of the last `MOVEMENT_DAYS` days (a transfer is out of one branch and into another).
     *
     * @return array{labels: list<string>, in: list<string>, out: list<string>}
     */
    private function movement(?int $locationId, CarbonImmutable $today): array
    {
        $from = $today->subDays(self::MOVEMENT_DAYS - 1);
        $rows = StockMovement::query()->where('moved_at', '>=', $from)->where('moved_at', '<', $today->addDay())
            ->when($locationId !== null, fn ($q) => $q->where('location_id', $locationId))
            ->groupByRaw('date(moved_at)')
            ->selectRaw('date(moved_at) as day, sum(case when quantity > 0 then abs(value) else 0 end) as value_in, sum(case when quantity < 0 then abs(value) else 0 end) as value_out')
            ->toBase()->get()->keyBy('day');

        $out = ['labels' => [], 'in' => [], 'out' => []];

        for ($day = $from; $day->lte($today); $day = $day->addDay()) {
            $row = $rows->get($day->toDateString());
            $out['labels'][] = $day->format('d M');
            $out['in'][] = bcadd((string) ($row->value_in ?? '0'), '0', 2);
            $out['out'][] = bcadd((string) ($row->value_out ?? '0'), '0', 2);
        }

        return $out;
    }

    /**
     * Batches with stock by how soon they expire, with the value in each bucket.
     *
     * @return list<array{key: string, label: string, batches: int, value: string}>
     */
    private function expiryBuckets(?int $locationId, CarbonImmutable $today): array
    {
        $buckets = [];

        foreach (self::EXPIRY_BUCKETS as $key => $label) {
            $buckets[$key] = ['key' => $key, 'label' => $label, 'batches' => [], 'value' => '0.00'];
        }

        $rows = StockBalance::query()->join('batches as bt', 'bt.id', '=', 'stock_balances.batch_id')
            ->where('stock_balances.quantity', '>', 0)->whereNull('bt.deleted_at')
            ->when($locationId !== null, fn ($q) => $q->where('stock_balances.location_id', $locationId))
            ->toBase()->get(['stock_balances.batch_id', 'stock_balances.value', 'bt.expiry_date', 'bt.status']);

        foreach ($rows as $row) {
            $expiry = $row->expiry_date === null ? null : CarbonImmutable::parse((string) $row->expiry_date)->startOfDay();
            $days = $expiry === null ? null : (int) $today->diffInDays($expiry, false);
            $key = match (true) {
                $row->status === 'expired' || ($days !== null && $days < 0) => 'expired',
                $days === null => 'none',
                $days <= 30 => 'd30',
                $days <= 60 => 'd60',
                $days <= 90 => 'd90',
                default => 'later',
            };
            $buckets[$key]['batches'][(int) $row->batch_id] = true;
            $buckets[$key]['value'] = bcadd($buckets[$key]['value'], bcadd((string) $row->value, '0', 2), 2);
        }

        return array_values(array_map(fn (array $b): array => ['key' => $b['key'], 'label' => $b['label'], 'batches' => count($b['batches']), 'value' => $b['value']], $buckets));
    }

    /** @return list<array{label: string, value: string}> stock value per branch, highest first */
    private function byBranch(?int $locationId): array
    {
        $names = Location::query()->pluck('name', 'id');

        return StockBalance::query()->where('quantity', '>', 0)->when($locationId !== null, fn ($q) => $q->where('location_id', $locationId))
            ->groupBy('location_id')->selectRaw('location_id, sum(value) as value')->orderByDesc('value')->toBase()->get()
            ->map(fn ($r): array => ['label' => (string) ($names[(int) $r->location_id] ?? '—'), 'value' => bcadd((string) $r->value, '0', 2)])->values()->all();
    }

    /** @return list<array{label: string, value: string}> stock value by how long ago it arrived (`StockAging`) */
    private function agingBuckets(?int $locationId, CarbonImmutable $today): array
    {
        $totals = array_map(fn () => '0.00', StockAging::BUCKETS);

        foreach ($this->aging->onHand($locationId, $today) as $place) {
            foreach ($place['buckets'] as $key => $bucket) {
                $totals[$key] = bcadd($totals[$key], $bucket['value'], 2);
            }
        }

        $out = [];

        foreach (StockAging::BUCKETS as $key => [, , $label]) {
            $out[] = ['label' => $label, 'value' => $totals[$key]];
        }

        return $out;
    }

    /**
     * @param  array<int, array{item_id: int, quantity: string, value: string, out: string, abc: string, fsn: string}>  $classified
     * @return list<array{item_id: int, code: string|null, name: string, unit: string|null, quantity: string, value: string, abc: string, fsn: string}>
     */
    private function topItems(array $classified): array
    {
        $top = array_slice($classified, 0, 10, true);

        if ($top === []) {
            return [];
        }

        $items = Item::query()->with('baseUnit:id,code')->whereIn('id', array_keys($top))->get(['id', 'code', 'name', 'base_unit_id'])->keyBy('id');
        $out = [];

        foreach ($top as $itemId => $row) {
            $item = $items->get($itemId);
            $out[] = [
                'item_id' => $itemId, 'code' => $item?->code, 'name' => (string) ($item->name ?? '—'), 'unit' => $item?->baseUnit?->code,
                'quantity' => $row['quantity'], 'value' => $row['value'], 'abc' => $row['abc'], 'fsn' => $row['fsn'],
            ];
        }

        return $out;
    }
}

@use('App\Modules\Analytics\Support\Fmt')
@use('App\Modules\Shared\Support\Format')
@php
    $qty = fn ($v) => rtrim(rtrim((string) $v, '0'), '.') ?: '0';
    $cards = $data['cards'];
    $classes = $data['classes'];
@endphp
<div class="space-y-6">
    <div class="flex flex-wrap items-end justify-between gap-3">
        <div class="max-w-3xl">
            <h1 class="text-2xl font-semibold text-slate-900">Inventory dashboard</h1>
            <p class="mt-1 text-sm text-slate-500">Stock value, what to reorder, what is running out or expiring, how stock moves and where the money is tied up — today, at the branches you work in.</p>
        </div>
        <div class="flex flex-wrap items-end gap-3">
            @if (count($branches) > 1)
                <div>
                    <label for="inv-branch" class="block text-xs text-slate-500">Branch</label>
                    <select id="inv-branch" wire:model.live="branch" class="input w-48">
                        <option value="">All my branches</option>
                        @foreach ($branches as $id => $name)<option value="{{ $id }}">{{ $name }}</option>@endforeach
                    </select>
                </div>
            @endif
            <a href="{{ route('inventory.stock') }}" wire:navigate class="btn-secondary">Stock on hand</a>
        </div>
    </div>

    <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3" data-testid="inventory-cards">
        @include('analytics.partials.stat', ['key' => 'value', 'label' => 'Stock value', 'value' => Fmt::compact($cards['value']), 'sub' => 'On hand, at moving average cost', 'tone' => 'green', 'title' => Format::inr($cards['value'])])
        @include('analytics.partials.stat', ['key' => 'items', 'label' => 'Items in stock', 'value' => number_format($cards['items']), 'sub' => 'Items with a quantity on hand', 'tone' => 'blue', 'url' => route('inventory.stock')])
        @include('analytics.partials.stat', ['key' => 'to_reorder', 'label' => 'To reorder', 'value' => number_format($cards['to_reorder']), 'sub' => 'At or below reorder level, counting what is on order', 'tone' => 'amber', 'url' => $data['can_reorder'] ? route('procurement.reorder') : null])
        @include('analytics.partials.stat', ['key' => 'out_of_stock', 'label' => 'Out of stock', 'value' => number_format($cards['out_of_stock']), 'sub' => 'Item and branch with stock levels set and nothing on hand', 'tone' => 'rose'])
        @include('analytics.partials.stat', ['key' => 'expiring', 'label' => 'Batches expiring within '.$cards['window_days'].' days', 'value' => number_format($cards['expiring']), 'sub' => Fmt::compact($cards['exposure']).' expiring or already expired', 'tone' => 'amber', 'url' => route('inventory.batches', ['show' => 'expiring'])])
        @include('analytics.partials.stat', ['key' => 'expired', 'label' => 'Expired, still in stock', 'value' => number_format($cards['expired']), 'sub' => 'Can be scrapped, not issued', 'tone' => 'rose', 'url' => route('inventory.batches', ['show' => 'expired'])])
    </div>

    <section class="card" aria-labelledby="inv-move">
        <div class="card-header"><h2 id="inv-move" class="text-sm font-semibold text-slate-900">Stock in and out <span class="font-normal text-slate-500">(value moved each day, last {{ \App\Modules\Inventory\Services\InventoryDashboard::MOVEMENT_DAYS }} days; a transfer is out of one branch and into another)</span></h2></div>
        <div class="card-body">
            @include('analytics.partials.chart', ['spec' => ['kind' => 'trend', 'labels' => $data['movement']['labels'], 'series' => [
                ['type' => 'line', 'label' => 'In', 'data' => $data['movement']['in'], 'color' => '#16a34a'],
                ['type' => 'line', 'label' => 'Out', 'data' => $data['movement']['out'], 'color' => '#ef4444'],
            ]], 'height' => 'h-64', 'label' => 'Value of stock moved in and out each day'])
        </div>
    </section>

    <div class="grid gap-5 lg:grid-cols-2">
        @foreach (['abc' => ['ABC classes', 'By the value of the stock on hand (Pareto)'], 'fsn' => ['Fast, slow and non-moving', 'By what went out against what is on hand']] as $kind => [$title, $note])
            <section class="card" aria-labelledby="inv-{{ $kind }}" data-testid="classes-{{ $kind }}">
                <div class="card-header"><h2 id="inv-{{ $kind }}" class="text-sm font-semibold text-slate-900">{{ $title }} <span class="font-normal text-slate-500">({{ $note }})</span></h2></div>
                <div class="card-body grid items-center gap-4 sm:grid-cols-2">
                    @if ($cards['items'] > 0)
                        @include('analytics.partials.chart', ['spec' => ['kind' => 'donut', 'money' => false, 'legend' => true, 'labels' => array_column($classes[$kind], 'label'), 'values' => array_column($classes[$kind], 'items')], 'height' => 'h-56', 'label' => $title])
                    @endif
                    <table class="data-table">
                        <thead><tr><th>Class</th><th class="text-right">Items</th><th class="text-right">Value</th></tr></thead>
                        <tbody>
                            @foreach ($classes[$kind] as $class => $row)
                                <tr wire:key="{{ $kind }}-{{ $class }}" data-class="{{ $class }}"><td>{{ $row['label'] }}</td><td class="text-right tabular-nums">{{ number_format($row['items']) }}</td><td class="text-right tabular-nums">{{ Fmt::compact($row['value']) }}</td></tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </section>
        @endforeach
    </div>

    <div class="grid gap-5 lg:grid-cols-2">
        <section class="card" aria-labelledby="inv-expiry">
            <div class="card-header"><h2 id="inv-expiry" class="text-sm font-semibold text-slate-900">Batches by expiry <span class="font-normal text-slate-500">(batches with stock)</span></h2></div>
            <div class="card-body">
                @include('analytics.partials.chart', ['spec' => ['kind' => 'bars', 'money' => false, 'integer' => true, 'labels' => array_column($data['expiry'], 'label'), 'values' => array_column($data['expiry'], 'batches'), 'color' => '#f59e0b'], 'height' => 'h-56', 'label' => 'Batches by how soon they expire'])
            </div>
        </section>
        <section class="card" aria-labelledby="inv-branches">
            <div class="card-header"><h2 id="inv-branches" class="text-sm font-semibold text-slate-900">Stock value by branch</h2></div>
            <div class="card-body">
                @if ($data['branches'] === [])
                    <p class="text-sm text-slate-500">No stock on hand.</p>
                @else
                    @include('analytics.partials.chart', ['spec' => ['kind' => 'bars', 'labels' => array_column($data['branches'], 'label'), 'values' => array_column($data['branches'], 'value'), 'color' => '#4f46e5'], 'height' => 'h-56', 'label' => 'Stock value by branch'])
                @endif
            </div>
        </section>
    </div>

    <section class="card" aria-labelledby="inv-age">
        <div class="card-header"><h2 id="inv-age" class="text-sm font-semibold text-slate-900">Stock by age <span class="font-normal text-slate-500">(value on hand by when it arrived, oldest stock used first)</span></h2></div>
        <div class="card-body">
            @include('analytics.partials.chart', ['spec' => ['kind' => 'bars', 'labels' => array_column($data['aging'], 'label'), 'values' => array_column($data['aging'], 'value'), 'color' => '#0891b2'], 'height' => 'h-48', 'label' => 'Stock value by age'])
        </div>
    </section>

    <section class="card" aria-labelledby="inv-top">
        <div class="card-header"><h2 id="inv-top" class="text-sm font-semibold text-slate-900">Where the money is <span class="font-normal text-slate-500">(top 10 items by stock value)</span></h2></div>
        <div class="table-wrap">
            <table class="data-table" data-testid="top-items">
                <thead><tr><th>Code</th><th>Item</th><th class="text-right">On hand</th><th class="text-right">Value</th><th>Class</th></tr></thead>
                <tbody>
                    @forelse ($data['top'] as $row)
                        <tr wire:key="top-{{ $row['item_id'] }}">
                            <td class="font-mono text-xs">{{ $row['code'] ?? '—' }}</td>
                            <td>{{ $row['name'] }}</td>
                            <td class="text-right tabular-nums">{{ $qty($row['quantity']) }} {{ $row['unit'] }}</td>
                            <td class="text-right tabular-nums">{{ Format::inr($row['value']) }}</td>
                            <td><span class="badge bg-slate-100 text-slate-700">{{ $row['abc'] }}</span> <span class="text-xs text-slate-500">{{ \App\Modules\Inventory\Services\StockClassification::FSN[$row['fsn']] }}</span></td>
                        </tr>
                    @empty
                        <tr><td colspan="5" class="py-8 text-center text-slate-500">No stock on hand.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

    @if ($data['reorder'] !== [])
        <section class="card" aria-labelledby="inv-reorder">
            <div class="card-header flex items-center justify-between gap-3">
                <h2 id="inv-reorder" class="text-sm font-semibold text-slate-900">To reorder</h2>
                @if ($data['can_reorder'])<a href="{{ route('procurement.reorder') }}" wire:navigate class="inline-flex min-h-7 items-center text-sm font-medium text-brand-600 hover:underline">All suggestions</a>@endif
            </div>
            <div class="table-wrap">
                <table class="data-table">
                    <thead><tr><th>Item</th><th>Branch</th><th class="text-right">On hand</th><th class="text-right">On order</th><th class="text-right">Reorder level</th></tr></thead>
                    <tbody>
                        @foreach ($data['reorder'] as $row)
                            <tr wire:key="re-{{ $row['item_id'] }}-{{ $row['location_id'] }}">
                                <td>{{ $row['item_name'] }}</td><td>{{ $row['location_name'] }}</td>
                                <td class="text-right tabular-nums">{{ $qty($row['on_hand']) }}</td><td class="text-right tabular-nums">{{ $qty($row['on_order']) }}</td><td class="text-right tabular-nums">{{ $qty($row['reorder_level']) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </section>
    @endif
</div>

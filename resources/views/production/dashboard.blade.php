@use('App\Modules\Analytics\Support\Fmt')
@use('App\Modules\Shared\Support\Format')
@php
    $qty = fn ($v) => rtrim(rtrim((string) $v, '0'), '.') ?: '0';
    $cards = $data['cards'];
@endphp
<div class="space-y-6">
    <div class="flex flex-wrap items-end justify-between gap-3">
        <div class="max-w-3xl">
            <h1 class="text-2xl font-semibold text-slate-900">Production dashboard</h1>
            <p class="mt-1 text-sm text-slate-500">{{ $periodLabel }}: {{ Format::date($from) }} to {{ Format::date($to) }}. Open and late orders, what was completed and reported, the yield of each item, and the deliveries coming up for items you make.</p>
        </div>
        <div class="flex flex-wrap items-end gap-3">
            <div>
                <label for="pr-range" class="block text-xs text-slate-500">Period</label>
                <select id="pr-range" wire:model.live="range" class="input w-48">
                    @foreach ($periods as $value => $label)<option value="{{ $value }}">{{ $label }}</option>@endforeach
                </select>
            </div>
            @if (count($branches) > 1)
                <div>
                    <label for="pr-branch" class="block text-xs text-slate-500">Branch</label>
                    <select id="pr-branch" wire:model.live="branch" class="input w-48">
                        <option value="">All my branches</option>
                        @foreach ($branches as $id => $name)<option value="{{ $id }}">{{ $name }}</option>@endforeach
                    </select>
                </div>
            @endif
            @if ($canPlan)<a href="{{ route('production.planning') }}" wire:navigate class="btn-secondary">Material plan</a>@endif
        </div>
    </div>

    <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3" data-testid="production-cards">
        @include('analytics.partials.stat', ['key' => 'open', 'label' => 'Open orders', 'value' => number_format($cards['open']), 'sub' => 'Draft, released or in progress', 'tone' => 'blue', 'url' => route('production.orders.index')])
        @include('analytics.partials.stat', ['key' => 'late', 'label' => 'Past their planned end', 'value' => number_format($cards['late']), 'sub' => 'Not finished, end date gone by', 'tone' => 'rose', 'url' => route('production.orders.index', ['state' => 'late'])])
        @include('analytics.partials.stat', ['key' => 'completed', 'label' => 'Completed in the period', 'value' => number_format($cards['completed']), 'sub' => 'Orders closed as completed', 'tone' => 'green', 'url' => route('production.orders.index', ['state' => 'completed'])])
        @include('analytics.partials.stat', ['key' => 'reports', 'label' => 'Output reports', 'value' => number_format($cards['reports']), 'sub' => 'Good and rejected output reported in the period', 'tone' => 'violet'])
        @include('analytics.partials.stat', ['key' => 'with_rejects', 'label' => 'Orders with rejects', 'value' => number_format($cards['with_rejects']), 'sub' => 'Rejected output reported in the period', 'tone' => 'amber'])
        @include('analytics.partials.stat', ['key' => 'material', 'label' => 'Material issued', 'value' => Fmt::compact($cards['material_value']), 'sub' => 'To production orders, at moving average', 'tone' => 'slate', 'title' => Format::inr($cards['material_value'])])
    </div>

    <div class="grid gap-5 lg:grid-cols-2">
        <section class="card" aria-labelledby="pr-states">
            <div class="card-header"><h2 id="pr-states" class="text-sm font-semibold text-slate-900">Orders by state <span class="font-normal text-slate-500">(all orders)</span></h2></div>
            <div class="card-body">
                @if (array_sum(array_column($data['states'], 'value')) === 0)
                    <p class="text-sm text-slate-500">No production orders yet.</p>
                @else
                    @include('analytics.partials.chart', ['spec' => ['kind' => 'donut', 'money' => false, 'legend' => true, 'labels' => array_column($data['states'], 'label'), 'values' => array_column($data['states'], 'value'),
                        'urls' => array_map(fn ($s) => route('production.orders.index', ['state' => $s['key']]), $data['states'])], 'height' => 'h-64', 'label' => 'Production orders by state'])
                @endif
            </div>
        </section>
        <section class="card" aria-labelledby="pr-trend">
            <div class="card-header"><h2 id="pr-trend" class="text-sm font-semibold text-slate-900">Released and completed by month <span class="font-normal text-slate-500">(the {{ \App\Modules\Production\Services\ProductionDashboard::TREND_MONTHS }} months to {{ Format::date($to) }})</span></h2></div>
            <div class="card-body">
                @include('analytics.partials.chart', ['spec' => ['kind' => 'trend', 'money' => false, 'integer' => true, 'labels' => $data['trend']['labels'], 'series' => [
                    ['type' => 'bar', 'label' => 'Completed', 'data' => $data['trend']['completed'], 'color' => '#16a34a'],
                    ['type' => 'line', 'label' => 'Released', 'data' => $data['trend']['released'], 'color' => '#2563eb'],
                ]], 'height' => 'h-64', 'label' => 'Production orders released and completed by month'])
            </div>
        </section>
    </div>

    <section class="card" aria-labelledby="pr-late">
        <div class="card-header flex items-center justify-between gap-3">
            <h2 id="pr-late" class="text-sm font-semibold text-slate-900">Late orders <span class="font-normal text-slate-500">(the longest late first)</span></h2>
            @if ($cards['late'] > count($data['late']))<a href="{{ route('production.orders.index', ['state' => 'late']) }}" wire:navigate class="text-sm font-medium text-brand-600 hover:underline">All {{ $cards['late'] }}</a>@endif
        </div>
        <div class="table-wrap">
            <table class="data-table" data-testid="late-orders">
                <thead><tr><th>Order</th><th>Item</th><th>Branch</th><th>Planned end</th><th class="text-right">Days late</th><th>State</th><th class="text-right">Still to make</th></tr></thead>
                <tbody>
                    @forelse ($data['late'] as $o)
                        <tr wire:key="late-{{ $o['id'] }}">
                            <td><a href="{{ route('production.orders.show', $o['id']) }}" wire:navigate class="font-medium text-brand-600 hover:underline">{{ $o['number'] }}</a></td>
                            <td>{{ $o['item'] }}</td><td>{{ $o['branch'] }}</td><td>{{ Format::date($o['planned_end']) }}</td>
                            <td class="text-right tabular-nums font-medium text-rose-700">{{ $o['days_late'] }}</td><td>{{ $o['state'] }}</td>
                            <td class="text-right tabular-nums">{{ $qty($o['still_to_make']) }} <span class="text-xs text-slate-500">of {{ $qty($o['planned']) }}</span></td>
                        </tr>
                    @empty
                        <tr><td colspan="7" class="py-8 text-center text-slate-500">No order is past its planned end.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

    <section class="card" aria-labelledby="pr-yield">
        <div class="card-header"><h2 id="pr-yield" class="text-sm font-semibold text-slate-900">Yield by item <span class="font-normal text-slate-500">(output reported in the period; good ÷ good and rejected, each item on its own)</span></h2></div>
        <div class="table-wrap">
            <table class="data-table" data-testid="yields">
                <thead><tr><th>Item</th><th class="text-right">Good</th><th class="text-right">Rejected</th><th class="text-right">Yield</th></tr></thead>
                <tbody>
                    @forelse ($data['yields'] as $y)
                        <tr wire:key="y-{{ $y['item_id'] }}">
                            <td>{{ $y['item'] }}</td>
                            <td class="text-right tabular-nums">{{ $qty($y['good']) }} {{ $y['unit'] }}</td>
                            <td class="text-right tabular-nums">{{ $qty($y['rejected']) }} {{ $y['unit'] }}</td>
                            <td class="text-right tabular-nums font-medium">{{ $y['yield'] === null ? '—' : $y['yield'].' %' }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="4" class="py-8 text-center text-slate-500">No output was reported in this period.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

    @if ($data['deliveries'] !== null)
        <section class="card" aria-labelledby="pr-deliveries">
            <div class="card-header">
                <h2 id="pr-deliveries" class="text-sm font-semibold text-slate-900">Deliveries coming up for items you make <span class="font-normal text-slate-500">(approved sales orders due in the next {{ \App\Modules\Production\Services\ProductionDashboard::DELIVERY_DAYS }} days, for items with an approved bill of materials)</span></h2>
                <p class="mt-1 text-xs text-slate-500">Shown beside the stock at the order’s branch and what open production orders there will still make. Sales do not take stock yet, so this does not say whether an order is covered — that is for the planner to judge.</p>
            </div>
            <div class="table-wrap">
                <table class="data-table" data-testid="deliveries">
                    <thead><tr><th>Sales order</th><th>Customer</th><th>Item</th><th class="text-right">Ordered</th><th>Deliver by</th><th class="text-right">On hand</th><th class="text-right">Being made</th></tr></thead>
                    <tbody>
                        @forelse ($data['deliveries'] as $i => $d)
                            <tr wire:key="dl-{{ $i }}">
                                <td><a href="{{ route('sales.orders.show', $d['order_id']) }}" wire:navigate class="font-medium text-brand-600 hover:underline">{{ $d['so_number'] }}</a></td>
                                <td>{{ $d['customer'] }}</td><td>{{ $d['item'] }}</td>
                                <td class="text-right tabular-nums">{{ $qty($d['quantity']) }} {{ $d['unit'] }}</td>
                                <td>{{ Format::date($d['delivery_date']) }}</td>
                                <td class="text-right tabular-nums">{{ $qty($d['on_hand']) }}</td>
                                <td class="text-right tabular-nums">{{ $qty($d['still_to_make']) }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="7" class="py-8 text-center text-slate-500">No approved sales order for an item you make is due in the next {{ \App\Modules\Production\Services\ProductionDashboard::DELIVERY_DAYS }} days.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>
    @endif
</div>

@use('App\Modules\Analytics\Support\Fmt')
@use('App\Modules\Shared\Support\Format')
@php
    $qty = fn ($v) => rtrim(rtrim((string) $v, '0'), '.') ?: '0';
    $cards = $data['cards'];
@endphp
<div class="space-y-6">
    <div class="flex flex-wrap items-end justify-between gap-3">
        <div class="max-w-3xl">
            <h1 class="text-2xl font-semibold text-slate-900">Purchase dashboard</h1>
            <p class="mt-1 text-sm text-slate-500">{{ $periodLabel }}: {{ Format::date($from) }} to {{ Format::date($to) }}. What suppliers still owe, what was ordered and received, who you buy from and where order prices are away from standard cost.</p>
        </div>
        <div class="flex flex-wrap items-end gap-3">
            <div>
                <label for="pd-range" class="block text-xs text-slate-500">Period</label>
                <select id="pd-range" wire:model.live="range" class="input w-48">
                    @foreach ($periods as $value => $label)<option value="{{ $value }}">{{ $label }}</option>@endforeach
                </select>
            </div>
            @if (count($branches) > 1)
                <div>
                    <label for="pd-branch" class="block text-xs text-slate-500">Branch</label>
                    <select id="pd-branch" wire:model.live="branch" class="input w-48">
                        <option value="">All my branches</option>
                        @foreach ($branches as $id => $name)<option value="{{ $id }}">{{ $name }}</option>@endforeach
                    </select>
                </div>
            @endif
            <a href="{{ route('procurement.vendors') }}" wire:navigate class="btn-secondary">Vendor performance</a>
        </div>
    </div>

    <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4" data-testid="purchase-cards">
        @include('analytics.partials.stat', ['key' => 'overdue', 'label' => 'Overdue from suppliers', 'value' => number_format($cards['overdue_lines']), 'sub' => 'Lines past their expected date, on '.$cards['overdue_orders'].' '.($cards['overdue_orders'] === 1 ? 'order' : 'orders'), 'tone' => 'rose', 'url' => '#overdue'])
        @include('analytics.partials.stat', ['key' => 'due_today', 'label' => 'Due today', 'value' => number_format($cards['due_today']), 'sub' => 'Lines expected today', 'tone' => 'blue'])
        @include('analytics.partials.stat', ['key' => 'open_orders', 'label' => 'Orders with goods still due', 'value' => number_format($cards['open_orders']), 'sub' => 'Approved, open, not fully received', 'tone' => 'amber', 'url' => route('procurement.orders.index')])
        @include('analytics.partials.stat', ['key' => 'awaiting', 'label' => 'Waiting for approval', 'value' => number_format($cards['awaiting_approval']), 'sub' => 'Purchase orders submitted, not yet decided', 'tone' => 'violet', 'url' => route('procurement.orders.index', ['approval' => 'pending'])])
        @include('analytics.partials.stat', ['key' => 'ordered', 'label' => 'Ordered in the period', 'value' => Fmt::compact($cards['ordered_value']), 'sub' => number_format($cards['ordered_count']).' approved orders, before tax', 'tone' => 'green', 'title' => Format::inr($cards['ordered_value'])])
        @include('analytics.partials.stat', ['key' => 'received', 'label' => 'Received in the period', 'value' => Fmt::compact($cards['received_value']), 'sub' => 'Accepted on approved receipts, at receipt cost', 'tone' => 'green', 'title' => Format::inr($cards['received_value'])])
    </div>

    <div class="grid gap-5 lg:grid-cols-2">
        <section class="card" aria-labelledby="pd-trend">
            <div class="card-header"><h2 id="pd-trend" class="text-sm font-semibold text-slate-900">Ordered and received by month <span class="font-normal text-slate-500">(the {{ \App\Modules\Procurement\Services\PurchaseDashboard::TREND_MONTHS }} months to {{ Format::date($to) }})</span></h2></div>
            <div class="card-body">
                @include('analytics.partials.chart', ['spec' => ['kind' => 'trend', 'labels' => $data['trend']['labels'], 'series' => [
                    ['type' => 'bar', 'label' => 'Ordered', 'data' => $data['trend']['ordered'], 'color' => '#2563eb'],
                    ['type' => 'line', 'label' => 'Received', 'data' => $data['trend']['received'], 'color' => '#16a34a'],
                ]], 'height' => 'h-64', 'label' => 'Purchase value ordered and received by month'])
            </div>
        </section>
        <section class="card" aria-labelledby="pd-suppliers">
            <div class="card-header"><h2 id="pd-suppliers" class="text-sm font-semibold text-slate-900">Top suppliers by value ordered <span class="font-normal text-slate-500">(in the period)</span></h2></div>
            <div class="card-body">
                @if ($data['suppliers'] === [])
                    <p class="text-sm text-slate-500">Nothing was ordered in this period.</p>
                @else
                    @include('analytics.partials.chart', ['spec' => ['kind' => 'bars', 'labels' => array_column($data['suppliers'], 'label'), 'values' => array_column($data['suppliers'], 'value'), 'color' => '#16a34a'], 'height' => 'h-64', 'label' => 'Top suppliers by value ordered'])
                @endif
            </div>
        </section>
    </div>

    <section id="overdue" class="card scroll-mt-20" aria-labelledby="pd-overdue">
        <div class="card-header"><h2 id="pd-overdue" class="text-sm font-semibold text-slate-900">Overdue from suppliers <span class="font-normal text-slate-500">(the oldest first)</span></h2></div>
        <div class="table-wrap">
            <table class="data-table" data-testid="overdue-lines">
                <thead><tr><th>Order</th><th>Supplier</th><th>Item</th><th class="text-right">Still due</th><th>Expected</th><th class="text-right">Days late</th></tr></thead>
                <tbody>
                    @forelse ($data['overdue'] as $line)
                        <tr wire:key="od-{{ $line['id'] }}">
                            <td><a href="{{ route('procurement.orders.show', $line['purchase_order_id']) }}" wire:navigate class="font-medium text-brand-600 hover:underline">{{ $line['po_number'] }}</a></td>
                            <td>{{ $line['supplier_name'] }}</td>
                            <td>{{ $line['item_name'] }}</td>
                            <td class="text-right tabular-nums">{{ $qty($line['left']) }}</td>
                            <td>{{ Format::date($line['expected_date']) }}</td>
                            <td class="text-right tabular-nums font-medium text-rose-700">{{ $line['days_late'] }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="6" class="py-8 text-center text-slate-500">Nothing is overdue.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

    @if ($data['prices'] !== null)
        <section class="card" aria-labelledby="pd-prices">
            <div class="card-header">
                <h2 id="pd-prices" class="text-sm font-semibold text-slate-900">Order prices against standard cost <span class="font-normal text-slate-500">(lines ordered in the period, the largest difference in value first; the item’s current standard cost, per base unit)</span></h2>
            </div>
            <div class="table-wrap">
                <table class="data-table" data-testid="price-differences">
                    <thead><tr><th>Order</th><th>Supplier</th><th>Item</th><th class="text-right">Price</th><th class="text-right">Standard</th><th class="text-right">Per unit</th><th class="text-right">On the line</th></tr></thead>
                    <tbody>
                        @forelse ($data['prices'] as $i => $row)
                            <tr wire:key="pr-{{ $i }}">
                                <td><a href="{{ route('procurement.orders.show', $row['purchase_order_id']) }}" wire:navigate class="font-medium text-brand-600 hover:underline">{{ $row['po_number'] }}</a></td>
                                <td>{{ $row['supplier'] }}</td>
                                <td>{{ $row['item'] }}</td>
                                <td class="text-right tabular-nums">{{ Format::inr($row['price']) }}</td>
                                <td class="text-right tabular-nums">{{ Format::inr($row['standard']) }}</td>
                                <td @class(['text-right tabular-nums', 'text-rose-700' => ! str_starts_with($row['per_unit'], '-'), 'text-emerald-700' => str_starts_with($row['per_unit'], '-')])>{{ str_starts_with($row['per_unit'], '-') ? '' : '+' }}{{ Format::inr($row['per_unit']) }}</td>
                                <td @class(['text-right tabular-nums font-medium', 'text-rose-700' => ! str_starts_with($row['difference'], '-'), 'text-emerald-700' => str_starts_with($row['difference'], '-')])>{{ str_starts_with($row['difference'], '-') ? '' : '+' }}{{ Format::inr($row['difference']) }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="7" class="py-8 text-center text-slate-500">No line in this period is priced away from its item’s standard cost (items with no standard cost are left out).</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>
    @endif
</div>

@php
    $grades = ['A' => 'bg-emerald-100 text-emerald-800', 'B' => 'bg-sky-100 text-sky-800', 'C' => 'bg-amber-100 text-amber-800', 'D' => 'bg-rose-100 text-rose-800'];
    $money = fn ($v) => '₹ '.number_format((float) $v, 2);
    $pct = fn ($v) => $v === null ? '—' : $v.' %';
@endphp
<div class="space-y-5">
    <div class="max-w-3xl">
        <h1 class="text-2xl font-semibold text-slate-900">Vendor performance</h1>
        <p class="mt-1 text-sm text-slate-500">How each supplier did on <strong>delivery</strong> (received on or before the order’s expected date), <strong>quality</strong> (the value of goods accepted out of everything received) and <strong>price</strong> (against the items’ standard cost), with a weighted score and a grade. It rates the figures; it decides nothing about a supplier.</p>
    </div>

    <div class="card">
        <div class="card-body">
            <div class="grid gap-3 sm:grid-cols-3">
                <div>
                    <label for="vp-from" class="label">From</label>
                    <input id="vp-from" type="date" wire:model.live="from" value="{{ $start }}" class="input">
                </div>
                <div>
                    <label for="vp-to" class="label">To</label>
                    <input id="vp-to" type="date" wire:model.live="to" value="{{ $end }}" class="input">
                </div>
                <div>
                    <label for="vp-branch" class="label">Branch</label>
                    <select id="vp-branch" wire:model.live="branch" class="input">
                        <option value="">All my branches</option>
                        @foreach ($branches as $id => $name)<option value="{{ $id }}">{{ $name }}</option>@endforeach
                    </select>
                </div>
            </div>
            <p class="mt-3 text-xs text-slate-500">Showing {{ \Illuminate\Support\Carbon::parse($start)->format('d-m-Y') }} to {{ \Illuminate\Support\Carbon::parse($end)->format('d-m-Y') }}. Receipts are counted by their date, orders by theirs.</p>
            @if ($problem)<div class="mt-3 rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-800" role="alert">{{ $problem }}</div>@endif
        </div>
    </div>

    <section class="card" aria-labelledby="vp-list">
        <div class="card-header"><h2 id="vp-list" class="text-sm font-semibold text-slate-900">Suppliers, best score first</h2></div>
        <div class="table-wrap">
            <table class="data-table">
                <thead>
                    <tr>
                        <th>Supplier</th><th class="text-right">Lines received</th><th class="text-right">On time</th><th class="text-right">Late</th><th class="text-right">Overdue, still open</th>
                        <th class="text-right">Accepted</th><th class="text-right">Rejected value</th><th class="text-right">Price vs standard</th><th class="text-right">Score</th><th>Grade</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($rows as $r)
                        <tr wire:key="vp-{{ $r['supplier_id'] }}">
                            <td class="font-medium text-slate-900">{{ $r['supplier_name'] }}</td>
                            <td class="text-right tabular-nums">{{ $r['deliveries'] }}</td>
                            <td class="text-right tabular-nums">{{ $pct($r['on_time_percent']) }}</td>
                            <td class="text-right tabular-nums">{{ $r['late'] }}@if ($r['average_days_late'] !== null)<span class="block text-xs text-slate-500">{{ $r['average_days_late'] }} days on average</span>@endif</td>
                            <td class="text-right tabular-nums {{ $r['overdue_open'] > 0 ? 'font-semibold text-rose-700' : '' }}">{{ $r['overdue_open'] }}</td>
                            <td class="text-right tabular-nums">{{ $pct($r['quality_percent']) }}</td>
                            <td class="text-right tabular-nums">{{ bccomp($r['rejected_value'], '0', 2) > 0 ? $money($r['rejected_value']) : '—' }}</td>
                            <td class="text-right tabular-nums">{{ $pct($r['price_index']) }}</td>
                            <td class="text-right font-semibold tabular-nums">{{ $r['score'] ?? '—' }}</td>
                            <td>@if (isset($grades[$r['grade']]))<span class="badge {{ $grades[$r['grade']] }}">{{ $r['grade'] }}</span>@else<span class="text-xs text-slate-500">{{ $r['grade'] }}</span>@endif</td>
                        </tr>
                    @empty
                        <tr><td colspan="10" class="py-10 text-center text-slate-500">No approved receipts or orders in this period.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

    <section class="card" aria-labelledby="vp-how">
        <div class="card-header"><h2 id="vp-how" class="text-sm font-semibold text-slate-900">How the score is worked out</h2></div>
        <div class="card-body space-y-2 text-sm text-slate-600">
            <p>Only <strong>approved</strong> receipts and <strong>approved, uncancelled</strong> orders count. A line still owing after its expected date counts as late, so a supplier is not rated well for the few things it did bring.</p>
            <p>Score = the weighted average of the marks that could be worked out: delivery {{ $weights['delivery'] }}, quality {{ $weights['quality'] }}, price {{ $weights['price'] }}. A mark with nothing to measure (no deliveries, or no standard cost on the items bought) is left out and the others share its weight. Price mark: 100 at or below standard cost, minus {{ $weights['penalty'] }} for every 1 % above it.</p>
            <p>Grades: A from {{ $weights['a'] }}, B from {{ $weights['b'] }}, C from {{ $weights['c'] }}, otherwise D. The weights and cut-offs are company settings (Administration → Settings → Vendor rating).</p>
        </div>
    </section>
</div>

@php
    $qty = fn ($v) => rtrim(rtrim((string) $v, '0'), '.') ?: '0';
    $date = fn ($d) => $d ? \Illuminate\Support\Carbon::parse($d)->format('d-m-Y') : '—';
    $actions = ['buy' => ['Buy', 'bg-amber-100 text-amber-800'], 'make' => ['Make', 'bg-sky-100 text-sky-800'], 'covered' => ['Covered', 'bg-emerald-100 text-emerald-800']];
@endphp
<div class="space-y-5">
    <div class="flex flex-wrap items-center justify-between gap-3">
        <div class="max-w-3xl">
            <h1 class="text-2xl font-semibold text-slate-900">Material plan</h1>
            <p class="mt-1 text-sm text-slate-500">What the open production orders still need of each item, against the stock that can be used, what is due from suppliers and what is already being made. A short item with a bill of its own is shown as <strong>Make</strong> and its components are added to the list, down to raw materials. It only proposes: nothing is ordered, reserved or planned for you, and it does not forecast when stock will run out.</p>
        </div>
        @if ($canOrder)<a href="{{ route('procurement.orders.create') }}" wire:navigate class="btn-primary">New purchase order</a>@endif
    </div>

    <div class="card">
        <div class="card-body space-y-4">
            <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                <div>
                    <label for="mp-scope" class="label">Plan for</label>
                    <select id="mp-scope" wire:model.live="scope" class="input">
                        <option value="all">Every open order together</option>
                        <option value="order">One production order</option>
                        <option value="what_if">What if we make…</option>
                    </select>
                </div>
                @if ($mode === 'order')
                    <div>
                        <label for="mp-order" class="label">Production order</label>
                        <select id="mp-order" wire:model.live="orderId" class="input">
                            <option value="">Choose an order</option>
                            @foreach ($open as $o)<option value="{{ $o->id }}">{{ $o->order_number }} · {{ $o->item_name }} ({{ $qty($o->planned_quantity) }})</option>@endforeach
                        </select>
                    </div>
                @endif
                @if ($mode !== 'what_if')
                    <div>
                        <label for="mp-branch" class="label">Branch</label>
                        <select id="mp-branch" wire:model.live="branch" class="input">
                            <option value="">All my branches</option>
                            @foreach ($branches as $id => $name)<option value="{{ $id }}">{{ $name }}</option>@endforeach
                        </select>
                    </div>
                @endif
                <div>
                    <label for="mp-show" class="label">Show</label>
                    <select id="mp-show" wire:model.live="show" class="input">
                        <option value="short">Only what is short</option>
                        <option value="all">Everything needed</option>
                    </select>
                </div>
            </div>

            @if ($mode === 'what_if')
                <div class="space-y-2">
                    <p class="text-sm text-slate-600">Type what you would make, at which branch, and the plan shows what it would take beyond what is already on hand, due and being made. It does not create an order.</p>
                    @foreach ($whatIf as $i => $line)
                        <div class="grid gap-2 sm:grid-cols-[2fr_1fr_1fr_auto]" wire:key="wi-{{ $i }}">
                            <div>
                                <label for="wi-item-{{ $i }}" class="sr-only">Item to make</label>
                                <select id="wi-item-{{ $i }}" wire:model.live="whatIf.{{ $i }}.item_id" class="input">
                                    <option value="">Item with an approved bill</option>
                                    @foreach ($makeable as $id => $name)<option value="{{ $id }}">{{ $name }}</option>@endforeach
                                </select>
                            </div>
                            <div>
                                <label for="wi-loc-{{ $i }}" class="sr-only">Branch</label>
                                <select id="wi-loc-{{ $i }}" wire:model.live="whatIf.{{ $i }}.location_id" class="input">
                                    <option value="">Branch</option>
                                    @foreach ($branches as $id => $name)<option value="{{ $id }}">{{ $name }}</option>@endforeach
                                </select>
                            </div>
                            <div>
                                <label for="wi-qty-{{ $i }}" class="sr-only">Quantity</label>
                                <input id="wi-qty-{{ $i }}" type="text" inputmode="decimal" autocomplete="off" placeholder="Quantity" wire:model.live.debounce.600ms="whatIf.{{ $i }}.quantity" class="input">
                            </div>
                            <button type="button" wire:click="removeLine({{ $i }})" class="btn-ghost" aria-label="Remove row {{ $i + 1 }}">Remove</button>
                        </div>
                    @endforeach
                    @if (count($whatIf) < \App\Modules\Production\Http\Livewire\MaterialPlan::MAX_WHAT_IF)<button type="button" wire:click="addLine" class="btn-secondary">Add another item</button>@endif
                </div>
            @endif

            @if ($problem)<div class="rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-800" role="alert">{{ $problem }}</div>@endif
        </div>
    </div>

    <div class="grid gap-3 sm:grid-cols-3">
        <div class="card card-body"><p class="text-xs text-slate-500">Orders in this plan</p><p class="mt-1 text-2xl font-semibold tabular-nums text-slate-900">{{ count($plan['orders']) }}</p></div>
        <div class="card card-body"><p class="text-xs text-slate-500">Items short</p><p class="mt-1 text-2xl font-semibold tabular-nums {{ $plan['short'] > 0 ? 'text-rose-700' : 'text-emerald-700' }}">{{ $plan['short'] }}</p></div>
        <div class="card card-body">
            <p class="text-xs text-slate-500">Estimated purchase value</p>
            <p class="mt-1 text-2xl font-semibold tabular-nums text-slate-900">₹ {{ number_format((float) $plan['estimate'], 2) }}</p>
            @if ($plan['estimate_missing'] > 0)<p class="mt-1 text-xs text-amber-700">{{ $plan['estimate_missing'] }} short {{ \Illuminate\Support\Str::plural('item', $plan['estimate_missing']) }} with no cost are not in this figure.</p>@endif
        </div>
    </div>

    @if ($plan['orders'] !== [])
        <section class="card" aria-labelledby="mp-orders">
            <div class="card-header"><h2 id="mp-orders" class="text-sm font-semibold text-slate-900">Production orders in this plan</h2></div>
            <div class="table-wrap">
                <table class="data-table">
                    <thead><tr><th>Order</th><th>Item</th><th>Branch</th><th class="text-right">Planned</th><th>Starts</th><th>State</th><th class="text-right">Items short</th></tr></thead>
                    <tbody>
                        @foreach ($plan['orders'] as $o)
                            <tr wire:key="mpo-{{ $o['id'] }}">
                                <td><a href="{{ route('production.orders.show', $o['id']) }}" wire:navigate class="font-medium text-brand-700 hover:underline">{{ $o['number'] }}</a></td>
                                <td>{{ $o['item_name'] }}</td>
                                <td>{{ $o['branch'] }}</td>
                                <td class="text-right tabular-nums">{{ $qty($o['planned']) }}</td>
                                <td class="tabular-nums">{{ $date($o['starts']) }}</td>
                                <td>{{ \App\Modules\Production\Models\ProductionOrder::STATES[$o['state']] ?? $o['state'] }}</td>
                                <td class="text-right tabular-nums {{ $o['short_items'] > 0 ? 'font-semibold text-rose-700' : 'text-slate-500' }}">{{ $o['short_items'] }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </section>
    @endif

    <section class="card" aria-labelledby="mp-plan">
        <div class="card-header"><h2 id="mp-plan" class="text-sm font-semibold text-slate-900">What is needed</h2></div>
        <div class="table-wrap">
            <table class="data-table">
                <thead>
                    <tr>
                        <th>Item</th><th>Branch</th><th class="text-right">Required</th><th class="text-right">Usable stock</th><th class="text-right">Due on orders</th><th class="text-right">Being made</th><th class="text-right">Shortage</th>
                        <th>Action</th><th>Needed by</th><th>Order by</th><th>Supplier</th><th class="text-right">Estimated value</th><th>Needed for</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($rows as $r)
                        <tr wire:key="mp-{{ $r['item_id'] }}-{{ $r['location_id'] }}">
                            <td><span class="font-medium text-slate-900">{{ $r['item_name'] }}</span> <span class="font-mono text-xs text-slate-500">{{ $r['item_code'] }}</span></td>
                            <td>{{ $r['location_name'] }}</td>
                            <td class="text-right tabular-nums">{{ $qty($r['required']) }} <span class="text-xs text-slate-500">{{ $r['unit'] }}</span></td>
                            <td class="text-right tabular-nums">{{ $qty($r['on_hand']) }}@if (bccomp($r['held'], '0', 3) > 0)<span class="block text-xs text-amber-700" title="Expired, or on hold in quarantine: it cannot be used">{{ $qty($r['held']) }} on hold</span>@endif</td>
                            <td class="text-right tabular-nums">{{ $qty($r['on_order']) }}@if ($r['arrives_late'])<span class="block text-xs text-amber-700">arrives after it is needed</span>@endif</td>
                            <td class="text-right tabular-nums">{{ $qty($r['in_production']) }}</td>
                            <td class="text-right font-semibold tabular-nums {{ $r['action'] === 'covered' ? 'text-slate-400' : 'text-rose-700' }}">{{ $qty($r['shortage']) }}</td>
                            <td><span class="badge {{ $actions[$r['action']][1] }}">{{ $actions[$r['action']][0] }}</span></td>
                            <td class="tabular-nums">{{ $date($r['needed_by']) }}</td>
                            <td class="tabular-nums">{{ $date($r['order_by']) }}@if ($r['order_late'])<span class="block text-xs font-medium text-rose-700">already late</span>@endif</td>
                            <td>{{ $r['supplier_name'] ?? '—' }}@if ($r['lead_time_days'] !== null) <span class="text-xs text-slate-500">({{ $r['lead_time_days'] }} days)</span>@endif</td>
                            <td class="text-right tabular-nums">{{ $r['value'] !== null ? '₹ '.number_format((float) $r['value'], 2) : ($r['action'] === 'buy' ? 'no cost' : '—') }}</td>
                            <td class="max-w-xs text-xs text-slate-600">{{ $r['needed_for'] }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="13" class="py-10 text-center text-slate-500">
                            @if ($mode === 'what_if')Type an item and a quantity above to see what making it would take.
                            @elseif ($plan['orders'] === [])There are no open production orders to plan for.
                            @else Nothing is short: every item the orders need is covered by stock, what is due and what is being made.
                            @endif
                        </td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>
</div>

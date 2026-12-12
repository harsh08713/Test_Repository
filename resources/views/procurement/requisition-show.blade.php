@php use App\Modules\Shared\Support\Format; $qty = fn ($v) => rtrim(rtrim((string) $v, '0'), '.') ?: '0'; @endphp
<div class="mx-auto max-w-5xl space-y-5">
    <div class="flex flex-wrap items-start justify-between gap-3">
        <div class="min-w-0">
            <p class="text-sm text-slate-500"><a href="{{ route('procurement.requisitions.index') }}" wire:navigate class="hover:text-brand-700">Purchase requisitions</a> › {{ $requisition->location?->name }}</p>
            <h1 class="mt-1 text-2xl font-semibold text-slate-900">Requisition <span class="font-mono">{{ $requisition->requisition_number }}</span></h1>
            <div class="mt-2 flex flex-wrap items-center gap-2 text-sm">
                @if (! $requisition->isOpen()) <span class="badge bg-slate-200 text-slate-700">{{ ucfirst($requisition->state) }}</span> @endif
                <span class="badge {{ $requisition->approval_status->badge() }}">{{ $requisition->approval_status->label() }}</span>
                @if ($requisition->priority === 'urgent') <span class="badge bg-amber-100 text-amber-800">Urgent</span> @endif
                <span class="tabular-nums text-slate-600">Raised {{ $requisition->requisition_date->format('d-m-Y') }} by {{ $requisition->requester?->name }} · needed by {{ $requisition->needed_by->format('d-m-Y') }}</span>
            </div>
            <p class="mt-2 max-w-2xl text-sm text-slate-700">{{ $requisition->department ? $requisition->department->name.': ' : '' }}{{ $requisition->purpose }}</p>
        </div>
        <div class="flex flex-wrap gap-2">
            @if ($canOrder && $anyOpen) <a href="{{ route('procurement.orders.create', ['requisition' => $requisition->id]) }}" wire:navigate class="btn-primary">Order these items</a> @endif
            @if ($canAskPrices && $anyOpen) <a href="{{ route('procurement.rfqs.create', ['requisition' => $requisition->id]) }}" wire:navigate class="btn-secondary">Ask suppliers for prices</a> @endif
            @if ($canEdit) <a href="{{ route('procurement.requisitions.edit', $requisition) }}" wire:navigate class="btn-secondary">Edit</a> @endif
            @if ($canClose) <button type="button" wire:click="ask('close')" class="btn-secondary">Close…</button> @endif
            @if ($canCancel) <button type="button" wire:click="ask('cancel')" class="btn-ghost text-rose-600">Cancel it…</button> @endif
        </div>
    </div>

    <x-status />
    @error('workflow')<div class="rounded-lg border border-rose-200 bg-rose-50 px-3 py-2 text-sm text-rose-700" role="alert">{{ $message }}</div>@enderror

    @if (! $requisition->isOpen())
        <div class="rounded-lg border border-slate-200 bg-slate-50 px-3 py-2 text-sm text-slate-700">{{ ucfirst($requisition->state) }}{{ $requisition->closed_at ? ' on '.$requisition->closed_at->format('d-m-Y') : '' }}: {{ $requisition->close_reason }}</div>
    @endif

    <section class="card" aria-labelledby="s-lines">
        <div class="card-header"><h2 id="s-lines" class="text-sm font-semibold text-slate-900">Items</h2></div>
        <div class="table-wrap">
            <table class="data-table">
                <thead><tr><th>#</th><th>Item</th><th class="text-right">Asked for</th><th class="text-right">Estimate (₹)</th><th class="text-right">On approved orders</th><th class="text-right">On other orders</th><th class="text-right">Still open</th></tr></thead>
                <tbody>
                    @foreach ($requisition->items as $line)
                        <tr wire:key="rl-{{ $line->id }}">
                            <td class="tabular-nums text-slate-500">{{ $line->line_no }}</td>
                            <td class="font-medium text-slate-900">{{ $line->item_name }}@if ($line->notes) <span class="block text-xs font-normal text-slate-500">{{ $line->notes }}</span> @endif</td>
                            <td class="text-right tabular-nums">{{ $qty($line->quantity) }} {{ $line->unit?->code }}</td>
                            <td class="text-right tabular-nums">{{ $line->estimated_amount === null ? 'no cost' : Format::number($line->estimated_amount, 2) }}</td>
                            <td class="text-right tabular-nums">{{ $qty($figures[$line->id]['approved'] ?? 0) }}</td>
                            <td class="text-right tabular-nums">{{ $qty($figures[$line->id]['waiting'] ?? 0) }}</td>
                            <td class="text-right font-semibold tabular-nums">{{ $qty($figures[$line->id]['open'] ?? 0) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        <p class="border-t border-slate-100 px-5 py-3 text-sm text-slate-600">
            Estimate before tax: <span class="font-semibold tabular-nums text-slate-900">₹ {{ Format::number($requisition->estimated_value, 2) }}</span>
            <span class="block text-xs text-slate-500">{{ $requisition->lines_without_cost ? $requisition->lines_without_cost.' line(s) with no known cost are not counted. ' : '' }}Ordered and open quantities are in base units.</span>
        </p>
    </section>

    @if ($orders->isNotEmpty())
        <section class="card" aria-labelledby="s-orders">
            <div class="card-header"><h2 id="s-orders" class="text-sm font-semibold text-slate-900">Purchase orders</h2></div>
            <ul class="divide-y divide-slate-100 text-sm">
                @foreach ($orders as $o)
                    <li class="flex flex-wrap items-baseline justify-between gap-2 px-5 py-2.5" wire:key="po-{{ $o->id }}">
                        <span><a href="{{ route('procurement.orders.show', $o->id) }}" wire:navigate class="font-mono text-xs font-medium text-brand-700 hover:underline">{{ $o->po_number }}</a> · {{ $o->supplier_name }} · {{ $o->state === 'cancelled' ? 'cancelled' : $o->approval_status }}</span>
                        <span class="tabular-nums text-slate-600">{{ \Illuminate\Support\Carbon::parse($o->po_date)->format('d-m-Y') }}</span>
                    </li>
                @endforeach
            </ul>
        </section>
    @endif

    <livewire:shared.approval-panel type="purchase_requisition" :id="$requisition->id" :key="'ap-'.$requisition->id" />

    @if ($history->isNotEmpty())
        <section class="card" aria-labelledby="s-hist">
            <div class="card-header"><h2 id="s-hist" class="text-sm font-semibold text-slate-900">Audit trail</h2></div>
            <ul class="divide-y divide-slate-100 text-sm">
                @foreach ($history as $entry)
                    <li class="flex justify-between gap-3 px-5 py-2" wire:key="h-{{ $entry->id }}"><span>{{ str_replace('_', ' ', ucfirst((string) ($entry->event ?? $entry->description))) }} · {{ $entry->causer?->name ?? 'System' }}</span><span class="tabular-nums text-xs text-slate-500">{{ $entry->created_at?->format('d-m-Y H:i') }}</span></li>
                @endforeach
            </ul>
        </section>
    @endif

    @if ($ending !== '')
        <div class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto bg-slate-900/50 p-4 sm:p-8" role="dialog" aria-modal="true" aria-labelledby="e-title">
            <form wire:submit="confirmEnding" class="card w-full max-w-lg" novalidate>
                <div class="card-header"><h2 id="e-title" class="text-sm font-semibold text-slate-900">{{ $ending === 'close' ? 'Close' : 'Cancel' }} requisition {{ $requisition->requisition_number }}</h2></div>
                <div class="card-body">
                    <label for="e-reason" class="label">Why?</label>
                    <textarea id="e-reason" rows="3" wire:model="reason" class="input" maxlength="500"></textarea>
                    @error('reason')<p class="error">{{ $message }}</p>@enderror
                </div>
                <div class="flex justify-end gap-3 border-t border-slate-200 px-5 py-3">
                    <button type="button" wire:click="dismiss" class="btn-secondary">Keep it open</button>
                    <button type="submit" class="btn-primary">{{ $ending === 'close' ? 'Close it' : 'Cancel it' }}</button>
                </div>
            </form>
        </div>
    @endif
</div>

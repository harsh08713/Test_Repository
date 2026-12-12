@php
    use App\Modules\Procurement\Models\PurchaseReturnItem;
    use App\Modules\Shared\Support\Format;

    $qty = fn ($v) => rtrim(rtrim((string) $v, '0'), '.') ?: '0';
@endphp

<div class="mx-auto max-w-5xl space-y-5">
    <div class="flex flex-wrap items-start justify-between gap-3">
        <div class="min-w-0">
            <p class="text-sm text-slate-500"><a href="{{ route('procurement.returns.index') }}" wire:navigate class="hover:text-brand-700">Purchase returns</a> › {{ $return->location?->name }}</p>
            <h1 class="mt-1 text-2xl font-semibold text-slate-900">{{ $return->supplier_name }} <span class="font-mono text-base font-normal text-slate-500">{{ $return->return_number }}</span></h1>
            <div class="mt-2 flex flex-wrap items-center gap-2 text-sm">
                <span class="badge {{ $return->approval_status->badge() }}" data-testid="return-status">{{ $return->approval_status->label() }}</span>
                @if ($return->isApproved())<span class="badge {{ $return->isPosted() ? 'bg-emerald-100 text-emerald-800' : 'bg-rose-100 text-rose-800' }}" data-testid="return-posted">{{ $return->isPosted() ? 'Out of stock' : 'Not yet out of stock' }}</span>@endif
                <span class="tabular-nums text-slate-600">Dated {{ $return->return_date->format('j M Y') }}</span>
                <span class="text-slate-600">Against receipt
                    @if ($canViewGrn)<a href="{{ route('procurement.grns.show', $return->grn) }}" wire:navigate class="font-mono text-xs text-brand-700 hover:underline">{{ $return->grn->grn_number }}</a>@else<span class="font-mono text-xs">{{ $return->grn?->grn_number }}</span>@endif</span>
            </div>
        </div>
        <div class="flex flex-wrap gap-2">
            @if ($canEdit)<a href="{{ route('procurement.returns.edit', $return) }}" wire:navigate class="btn-primary">Edit</a>@endif
            @if ($canPost)<button type="button" wire:click="postNow" class="btn-secondary">Take out of stock now</button>@endif
            <a href="{{ route('procurement.returns.pdf', $return) }}" class="btn-secondary" data-testid="return-pdf">{{ $return->isApproved() ? 'Debit note (PDF)' : 'Draft note (PDF)' }}</a>
        </div>
    </div>

    <x-status />
    @error('workflow')<div class="rounded-lg border border-rose-200 bg-rose-50 px-3 py-2 text-sm text-rose-700" role="alert">{{ $message }}</div>@enderror

    @if ($return->isPendingApproval())
        <div class="rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-900">This is waiting for approval, so it is locked.</div>
    @endif
    @if ($return->post_error && ! $return->isPosted())
        <div class="rounded-lg border border-rose-200 bg-rose-50 px-3 py-2 text-sm text-rose-800" role="alert">The goods could not be taken out of stock{{ $return->post_attempted_at ? ' ('.Format::dateTime($return->post_attempted_at).')' : '' }}: {{ $return->post_error }} It is tried again every fifteen minutes.</div>
    @endif

    <section class="card" aria-labelledby="s-value">
        <div class="card-header"><h2 id="s-value" class="text-sm font-semibold text-slate-900">Value</h2></div>
        <dl class="card-body grid gap-x-8 gap-y-3 sm:grid-cols-3">
            <div><dt class="text-xs text-slate-500">Debited to the supplier (before GST)</dt><dd class="text-lg font-semibold tabular-nums text-slate-900" data-testid="return-total">₹ {{ Format::number($return->total_value, 2) }}</dd></div>
            <div><dt class="text-xs text-slate-500">Of which goods out of stock</dt><dd class="text-lg font-semibold tabular-nums text-slate-900">₹ {{ Format::number($return->stock_value, 2) }}</dd></div>
            <div><dt class="text-xs text-slate-500">Vehicle</dt><dd class="text-lg font-semibold text-slate-900">{{ $return->vehicle_no ?? '—' }}</dd></div>
        </dl>
        <p class="border-t border-slate-100 px-5 py-3 text-sm text-slate-700"><span class="text-xs text-slate-500">Reason</span><br>{{ $return->reason }}</p>
    </section>

    <section class="card" aria-labelledby="s-lines">
        <div class="card-header"><h2 id="s-lines" class="text-sm font-semibold text-slate-900">Lines</h2></div>
        <div class="table-wrap">
            <table class="data-table">
                <thead><tr><th>#</th><th>Item</th><th>Goes back</th><th class="text-right">Quantity</th><th class="text-right">Cost / base unit (₹)</th><th class="text-right">Debit (₹)</th></tr></thead>
                <tbody>
                    @foreach ($return->items as $line)
                        <tr wire:key="pri-{{ $line->id }}">
                            <td class="tabular-nums text-slate-500">{{ $line->line_no }}</td>
                            <td class="font-medium text-slate-900">{{ $line->item_name }}@if ($line->batch_no)<span class="block text-xs font-normal text-slate-500">Batch {{ $line->batch_no }}</span>@endif</td>
                            <td>{{ PurchaseReturnItem::KINDS[$line->kind] ?? $line->kind }}</td>
                            <td class="text-right tabular-nums">{{ $qty($line->quantity) }} {{ $line->unit?->code }}</td>
                            <td class="text-right tabular-nums">{{ Format::number($line->unit_cost, 4) }}</td>
                            <td class="text-right tabular-nums">{{ Format::number($line->amount, 2) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </section>

    <livewire:shared.approval-panel type="purchase_return" :id="$return->id" :key="'ap-'.$return->id" />

    @if ($history->isNotEmpty())
        <section class="card" aria-labelledby="s-hist">
            <div class="card-header"><h2 id="s-hist" class="text-sm font-semibold text-slate-900">History</h2></div>
            <ul class="divide-y divide-slate-100 text-sm">
                @foreach ($history as $entry)
                    <li class="flex justify-between gap-3 px-5 py-2"><span>{{ $entry->event ?? $entry->description }} · {{ $entry->causer?->name }}</span><span class="tabular-nums text-xs text-slate-500">{{ $entry->created_at->format('j M Y H:i') }}</span></li>
                @endforeach
            </ul>
        </section>
    @endif
</div>

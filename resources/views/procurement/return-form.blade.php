@php
    use App\Modules\Shared\Support\Format;

    $qty = fn ($v) => rtrim(rtrim((string) $v, '0'), '.') ?: '0';
    $valued = fn (string $kind, int $id) => collect($preview['lines'])->first(fn ($l) => $l['kind'] === $kind && $l['grn_line']->id === $id);
@endphp

<div class="mx-auto max-w-5xl space-y-5">
    <div>
        <p class="text-sm text-slate-500"><a href="{{ route('procurement.grns.show', $grn) }}" wire:navigate class="hover:text-brand-700">Goods receipt {{ $grn->grn_number }}</a></p>
        <h1 class="mt-1 text-2xl font-semibold text-slate-900">{{ $editing ? 'Change the' : 'New' }} purchase return <span class="text-base font-normal text-slate-500">· {{ $grn->supplier_name }}</span></h1>
        <p class="mt-1 text-sm text-slate-500">How much of each line goes back to the supplier: goods that were <strong>accepted</strong> come out of stock when the return is approved; goods <strong>rejected</strong> at the receipt were never in stock and are only debited. Values are the receipt’s own cost, before GST.</p>
    </div>

    @error('form')<div class="rounded-lg border border-rose-200 bg-rose-50 px-3 py-2 text-sm text-rose-700" role="alert">{{ $message }}</div>@enderror

    <form wire:submit="save" class="space-y-5" novalidate>
        <section class="card" aria-labelledby="s-head">
            <div class="card-header"><h2 id="s-head" class="text-sm font-semibold text-slate-900">Why and when</h2></div>
            <div class="card-body grid gap-4 sm:grid-cols-3">
                <div>
                    <label for="pr-date" class="label">Date</label>
                    <input id="pr-date" type="date" wire:model="returnDate" min="{{ $grn->grn_date->toDateString() }}" max="{{ $today }}" class="input">
                    @error('return_date')<p class="error">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label for="pr-vehicle" class="label">Vehicle <span class="font-normal text-slate-500">(optional)</span></label>
                    <input id="pr-vehicle" type="text" wire:model="vehicleNo" class="input" maxlength="20" autocomplete="off" placeholder="GJ01AB1234">
                    @error('vehicle_no')<p class="error">{{ $message }}</p>@enderror
                </div>
                <div class="sm:col-span-3">
                    <label for="pr-reason" class="label">Reason</label>
                    <textarea id="pr-reason" rows="2" wire:model="reason" class="input" maxlength="1000" placeholder="Damaged in transit, wrong grade, excess supplied…"></textarea>
                    @error('reason')<p class="error">{{ $message }}</p>@enderror
                </div>
            </div>
        </section>

        <section class="card" aria-labelledby="s-lines">
            <div class="card-header"><h2 id="s-lines" class="text-sm font-semibold text-slate-900">Lines</h2></div>
            @error('lines')<p class="error px-5 pt-3">{{ $message }}</p>@enderror
            <div class="table-wrap">
                <table class="data-table">
                    <thead><tr><th>Item</th><th class="text-right">Accepted · can go back</th><th class="w-36">Return from stock</th><th class="text-right">Rejected · can go back</th><th class="w-36">Return rejected</th><th class="text-right">Debit (₹)</th></tr></thead>
                    <tbody>
                        @foreach ($lines as $line)
                            @php
                                $a = $valued('accepted', $line->id);
                                $r = $valued('rejected', $line->id);
                                $debit = bcadd($a['amount'] ?? '0', $r['amount'] ?? '0', 2);
                            @endphp
                            <tr wire:key="prl-{{ $line->id }}">
                                <td class="font-medium text-slate-900">{{ $line->item_name }}@if ($line->batch_no)<span class="block text-xs font-normal text-slate-500">Batch {{ $line->batch_no }}</span>@endif</td>
                                <td class="text-right tabular-nums">{{ $qty($line->accepted_quantity) }} · {{ $qty($left[$line->id.':accepted'] ?? '0') }} {{ $line->unit?->code }}</td>
                                <td>
                                    <label class="sr-only" for="qa-{{ $line->id }}">Quantity of accepted {{ $line->item_name }} to return</label>
                                    <input id="qa-{{ $line->id }}" type="text" inputmode="decimal" wire:model.live.debounce.600ms="quantities.accepted.{{ $line->id }}" class="input" autocomplete="off" @disabled(bccomp((string) ($left[$line->id.':accepted'] ?? '0'), '0', 3) <= 0 && ! isset($quantities['accepted'][$line->id]))>
                                    @if (isset($preview['errors']['lines.accepted.'.$line->id]))<p class="error">{{ $preview['errors']['lines.accepted.'.$line->id] }}</p>@endif
                                    @error('lines.accepted.'.$line->id)<p class="error">{{ $message }}</p>@enderror
                                </td>
                                <td class="text-right tabular-nums">{{ $qty($line->rejected_quantity) }} · {{ $qty($left[$line->id.':rejected'] ?? '0') }} {{ $line->unit?->code }}</td>
                                <td>
                                    <label class="sr-only" for="qr-{{ $line->id }}">Quantity of rejected {{ $line->item_name }} to return</label>
                                    <input id="qr-{{ $line->id }}" type="text" inputmode="decimal" wire:model.live.debounce.600ms="quantities.rejected.{{ $line->id }}" class="input" autocomplete="off" @disabled(bccomp((string) ($left[$line->id.':rejected'] ?? '0'), '0', 3) <= 0 && ! isset($quantities['rejected'][$line->id]))>
                                    @if (isset($preview['errors']['lines.rejected.'.$line->id]))<p class="error">{{ $preview['errors']['lines.rejected.'.$line->id] }}</p>@endif
                                    @error('lines.rejected.'.$line->id)<p class="error">{{ $message }}</p>@enderror
                                </td>
                                <td class="text-right tabular-nums">{{ bccomp($debit, '0', 2) > 0 ? Format::number($debit, 2) : '' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </section>

        @if ($preview['lines'] !== [])
            <dl class="grid gap-3 sm:grid-cols-2" data-testid="return-totals">
                <div class="card px-5 py-3"><dt class="text-xs text-slate-500">Debited to the supplier (before GST)</dt><dd class="text-xl font-semibold tabular-nums text-slate-900" data-total>₹ {{ Format::number($preview['total'], 2) }}</dd></div>
                <div class="card px-5 py-3"><dt class="text-xs text-slate-500">Of which goods out of stock</dt><dd class="text-xl font-semibold tabular-nums text-slate-900">₹ {{ Format::number($preview['stock_value'], 2) }}</dd></div>
            </dl>
        @endif

        <div class="flex justify-end gap-3">
            <a href="{{ route('procurement.grns.show', $grn) }}" wire:navigate class="btn-secondary">Cancel</a>
            <button type="submit" class="btn-primary" wire:loading.attr="disabled">Save as draft</button>
        </div>
    </form>
</div>

@php use App\Modules\Shared\Support\Format; @endphp
<div class="space-y-5">
    <div class="flex flex-wrap items-center justify-between gap-3">
        <div class="max-w-3xl">
            <h1 class="text-2xl font-semibold text-slate-900">Vouchers</h1>
            <p class="mt-1 text-sm text-slate-500">Payments, receipts, contras and journals. A voucher reaches the books when someone else approves it; a posted one is put right by reversing it.</p>
        </div>
        @if ($creatable !== [])
            <div class="flex flex-wrap gap-2">
                @foreach ($creatable as $type)
                    <a href="{{ route('accounts.vouchers.create', $type->value) }}" wire:navigate class="{{ $loop->first ? 'btn-primary' : 'btn-secondary' }}">{{ $type === \App\Modules\Accounting\Enums\VoucherType::Opening ? 'Opening balances' : 'New '.strtolower($type->label()) }}</a>
                @endforeach
            </div>
        @endif
    </div>

    <x-status />

    <div class="card">
        <div class="card-header flex-wrap">
            <x-filters :values="[$kind, $state, $branch, $from, $to]" id="voucher-filters">
                <x-slot:primary>
                    <label for="vc-search" class="sr-only">Search</label>
                    <input id="vc-search" type="search" wire:model.live.debounce.300ms="search" placeholder="Number, narration or reference…" class="input max-w-xs">
                </x-slot:primary>

                <label for="vc-kind" class="sr-only">Kind</label>
                <select id="vc-kind" wire:model.live="kind" class="input w-40">
                    <option value="">Every kind</option>
                    @foreach ($kinds as $type)<option value="{{ $type->value }}">{{ $type->label() }}</option>@endforeach
                </select>
                <label for="vc-state" class="sr-only">State</label>
                <select id="vc-state" wire:model.live="state" class="input w-48">
                    <option value="">Any state</option>
                    <option value="draft">Draft or sent back</option>
                    <option value="pending">Waiting for approval</option>
                    <option value="unposted">Approved, not posted</option>
                    <option value="posted">In the books</option>
                    <option value="cancelled">Cancelled</option>
                </select>
                <label for="vc-branch" class="sr-only">Branch</label>
                <select id="vc-branch" wire:model.live="branch" class="input w-44">
                    <option value="">All my branches</option>
                    @foreach ($branches as $id => $name)<option value="{{ $id }}">{{ $name }}</option>@endforeach
                </select>
                <label for="vc-from" class="sr-only">From</label>
                <input id="vc-from" type="date" wire:model.live="from" class="input w-40" aria-label="From">
                <label for="vc-to" class="sr-only">To</label>
                <input id="vc-to" type="date" wire:model.live="to" class="input w-40" aria-label="To">
            </x-filters>
        </div>
        <div class="table-wrap">
            <table class="data-table">
                <thead><tr><th>Voucher</th><th>Date</th><th>Kind</th><th>Account</th><th>Branch</th><th>State</th><th class="text-right">Amount (₹)</th></tr></thead>
                <tbody>
                    @forelse ($vouchers as $v)
                        @php
                            $first = $v->lines->first(fn ($l) => $l->ledger_id !== $v->head_ledger_id);
                            $others = $v->lines->filter(fn ($l) => $l->ledger_id !== $v->head_ledger_id)->count() - 1;
                        @endphp
                        <tr wire:key="vc-{{ $v->id }}">
                            <td><a href="{{ route('accounts.vouchers.show', $v) }}" wire:navigate class="font-mono text-xs font-medium text-brand-700 hover:underline">{{ $v->voucher_number }}</a></td>
                            <td class="tabular-nums">{{ $v->voucher_date->format('d-m-Y') }}</td>
                            <td>{{ $v->voucher_type->label() }}@if ($v->isReversal()) <span class="block text-xs text-slate-500">reversal</span> @endif @if ($v->isAutomatic()) <span class="block text-xs text-slate-500">automatic</span> @endif</td>
                            <td class="max-w-xs truncate">
                                {{ $first?->ledger?->name }}@if ($others > 0) <span class="text-xs text-slate-500">+{{ $others }} more</span> @endif
                                @if ($v->headLedger) <span class="block text-xs text-slate-500">{{ $v->voucher_type === \App\Modules\Accounting\Enums\VoucherType::Receipt ? 'into' : 'from' }} {{ $v->headLedger->name }}</span> @endif
                            </td>
                            <td>{{ $v->location?->name }}</td>
                            <td>
                                @if ($v->isCancelled() || $v->reversed_at || $v->isPosted())
                                    <span class="badge {{ $v->isPosted() && ! $v->reversed_at ? 'bg-emerald-100 text-emerald-800' : 'bg-slate-200 text-slate-700' }}">{{ $v->stateLabel() }}</span>
                                @else
                                    <span class="badge {{ $v->approval_status->badge() }}">{{ $v->approval_status->label() }}</span>
                                    @if ($v->isApproved()) <span class="block text-xs text-rose-700">not posted</span> @endif
                                @endif
                            </td>
                            <td class="text-right tabular-nums">{{ Format::number($v->total_amount, 2) }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="7" class="py-10 text-center text-slate-500">No vouchers to show.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if ($vouchers->hasPages())<div class="border-t border-slate-200 px-5 py-3">{{ $vouchers->links() }}</div>@endif
    </div>
</div>

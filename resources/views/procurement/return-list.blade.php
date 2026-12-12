@php
    use App\Modules\Shared\Support\Format;
@endphp
<div class="space-y-5">
    <div class="max-w-3xl">
        <h1 class="text-2xl font-semibold text-slate-900">Purchase returns</h1>
        <p class="mt-1 text-sm text-slate-500">Goods sent back to suppliers and the debit notes that go with them. A return is made from a goods receipt (open the receipt and choose <em>Return to supplier</em>); once approved, the accepted goods leave stock.</p>
    </div>

    <x-status />

    <div class="card">
        <div class="card-header flex-wrap gap-2">
            <label for="pr-q" class="sr-only">Search</label>
            <input id="pr-q" type="search" wire:model.live.debounce.400ms="search" class="input w-full sm:w-56" placeholder="Number or supplier" autocomplete="off">
            <label for="pr-status" class="sr-only">Status</label>
            <select id="pr-status" wire:model.live="status" class="input w-full sm:w-52">
                <option value="">Every status</option>
                <option value="draft">Draft</option>
                <option value="pending">Waiting for approval</option>
                <option value="approved">Approved</option>
                <option value="rejected">Sent back</option>
                <option value="unposted">Approved, not yet out of stock</option>
            </select>
            <label for="pr-branch" class="sr-only">Branch</label>
            <select id="pr-branch" wire:model.live="branch" class="input w-full sm:w-44"><option value="">All my branches</option>@foreach ($branches as $id => $name)<option value="{{ $id }}">{{ $name }}</option>@endforeach</select>
        </div>
        <div class="table-wrap">
            <table class="data-table">
                <thead><tr><th>Return</th><th>Supplier</th><th>Against receipt</th><th class="text-right">Debited (₹)</th><th>Status</th></tr></thead>
                <tbody>
                    @forelse ($returns as $r)
                        <tr wire:key="prn-{{ $r->id }}">
                            <td><a href="{{ route('procurement.returns.show', $r) }}" wire:navigate class="font-medium text-brand-700 hover:underline">{{ $r->return_number }}</a><span class="block text-xs text-slate-500">{{ $r->return_date->format('j M Y') }} · {{ $r->location?->name }}</span></td>
                            <td>{{ $r->supplier_name }}</td>
                            <td class="font-mono text-xs">{{ $r->grn?->grn_number }}</td>
                            <td class="text-right tabular-nums">{{ Format::number($r->total_value, 2) }}</td>
                            <td>
                                <span class="badge {{ $r->approval_status->badge() }}">{{ $r->approval_status->label() }}</span>
                                @if ($r->isApproved() && $r->posted_at === null)<span class="block text-xs text-rose-700">Not yet out of stock</span>@endif
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="5" class="py-10 text-center text-slate-500">No purchase returns{{ $search !== '' || $status !== '' || $branch !== '' ? ' match these filters' : ' yet' }}.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if ($returns->hasPages())<div class="border-t border-slate-100 px-5 py-3">{{ $returns->links() }}</div>@endif
    </div>
</div>

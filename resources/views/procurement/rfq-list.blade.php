<div class="space-y-5">
    <div class="flex flex-wrap items-center justify-between gap-3">
        <div class="max-w-3xl">
            <h1 class="text-2xl font-semibold text-slate-900">Supplier quotations</h1>
            <p class="mt-1 text-sm text-slate-500">Ask several suppliers to price the same items, compare what they quote, choose one per line and make the purchase orders from the choice.</p>
        </div>
        @if ($canCreate)<a href="{{ route('procurement.rfqs.create') }}" wire:navigate class="btn-primary">New request</a>@endif
    </div>

    <x-status />

    <div class="card">
        <div class="card-header flex-wrap">
            <x-filters :values="[$state, $branch]" id="rfq-filters">
                <x-slot:primary>
                    <label for="rfq-search" class="sr-only">Search</label>
                    <input id="rfq-search" type="search" wire:model.live.debounce.300ms="search" placeholder="Number, item or supplier…" class="input max-w-xs">
                </x-slot:primary>

                <label for="rfq-state" class="sr-only">State</label>
                <select id="rfq-state" wire:model.live="state" class="input w-48">
                    <option value="">Any state</option>
                    <option value="to_decide">Ready to decide</option>
                    @foreach ($states as $value => $label)<option value="{{ $value }}">{{ $label }}</option>@endforeach
                </select>
                <label for="rfq-branch" class="sr-only">Branch</label>
                <select id="rfq-branch" wire:model.live="branch" class="input w-44">
                    <option value="">All my branches</option>
                    @foreach ($branches as $id => $name)<option value="{{ $id }}">{{ $name }}</option>@endforeach
                </select>
            </x-filters>
        </div>
        <div class="table-wrap">
            <table class="data-table">
                <thead><tr><th>Request</th><th>Made</th><th>Reply by</th><th>Branch</th><th class="text-right">Lines</th><th class="text-right">Quoted</th><th>State</th></tr></thead>
                <tbody>
                    @forelse ($rfqs as $r)
                        <tr wire:key="rfq-{{ $r->id }}">
                            <td><a href="{{ route('procurement.rfqs.show', $r) }}" wire:navigate class="font-mono text-xs font-medium text-brand-700 hover:underline">{{ $r->rfq_number }}</a></td>
                            <td class="tabular-nums">{{ $r->rfq_date->format('d-m-Y') }}</td>
                            <td class="tabular-nums {{ $r->isSent() && $r->reply_by->isPast() && ! $r->reply_by->isToday() ? 'text-amber-700' : '' }}">{{ $r->reply_by->format('d-m-Y') }}</td>
                            <td>{{ $r->location?->name }}</td>
                            <td class="text-right tabular-nums">{{ $r->items_count }}</td>
                            <td class="text-right tabular-nums">{{ $r->quoted_count }} of {{ $r->suppliers_count }}</td>
                            <td><span class="badge {{ match ($r->state) { 'sent' => 'bg-sky-100 text-sky-800', 'awarded' => 'bg-emerald-100 text-emerald-800', 'cancelled' => 'bg-slate-200 text-slate-700', default => 'bg-amber-100 text-amber-800' } }}">{{ $states[$r->state] ?? $r->state }}</span></td>
                        </tr>
                    @empty
                        <tr><td colspan="7" class="py-10 text-center text-slate-500">No requests for quotation to show.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if ($rfqs->hasPages())<div class="border-t border-slate-200 px-5 py-3">{{ $rfqs->links() }}</div>@endif
    </div>
</div>

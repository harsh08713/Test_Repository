<div class="space-y-5">
    <div class="flex flex-wrap items-start justify-between gap-3">
        <div class="max-w-3xl">
            <h1 class="text-2xl font-semibold text-slate-900">Stock counts</h1>
            <p class="mt-1 text-sm text-slate-500">Physical stock-taking and cycle counts. A count copies what the books say, people record what they find, and once it is approved the difference goes into the stock ledger.</p>
        </div>
        @if ($canCreate)<a href="{{ route('inventory.counts.create') }}" wire:navigate class="btn-primary">Start a count</a>@endif
    </div>

    <x-status />

    <div class="card">
        <div class="card-header flex-wrap">
            <x-filters :values="[$standing, $branch]" id="count-filters">
                <x-slot:primary>
                    <label for="sc-search" class="sr-only">Search</label>
                    <input id="sc-search" type="search" wire:model.live.debounce.300ms="search" placeholder="Number or remarks…" class="input max-w-xs">
                </x-slot:primary>

                <label for="sc-standing" class="sr-only">Where it stands</label>
                <select id="sc-standing" wire:model.live="standing" class="input w-56">
                    <option value="">Anywhere</option>
                    @foreach (\App\Modules\Inventory\Http\Livewire\StockCountList::STANDING as $key => $label)
                        <option value="{{ $key }}">{{ $label }}</option>
                    @endforeach
                </select>
                @if (count($branches) > 1)
                    <label for="sc-branch" class="sr-only">Branch</label>
                    <select id="sc-branch" wire:model.live="branch" class="input w-48">
                        <option value="">Every branch</option>
                        @foreach ($branches as $id => $name)<option value="{{ $id }}">{{ $name }}</option>@endforeach
                    </select>
                @endif
            </x-filters>
        </div>
        <div class="table-wrap">
            <table class="data-table">
                <thead><tr><th>Count</th><th>Branch</th><th>Covers</th><th class="text-right">Lines</th><th class="text-right">Counted</th><th class="text-right">Differences</th><th>Stands</th><th>Date</th></tr></thead>
                <tbody>
                    @forelse ($counts as $c)
                        @php $t = $tallies->get($c->id); @endphp
                        <tr wire:key="sc-{{ $c->id }}">
                            <td><a href="{{ route('inventory.counts.show', $c) }}" wire:navigate class="font-mono text-xs font-medium text-brand-700 hover:underline">{{ $c->count_number }}</a></td>
                            <td>{{ $c->location?->name }}</td>
                            <td class="text-slate-600">{{ $c->coverageLabel() }}</td>
                            <td class="text-right tabular-nums">{{ number_format((int) ($t->lines_total ?? 0)) }}</td>
                            <td class="text-right tabular-nums">{{ number_format((int) ($t->counted ?? 0)) }}</td>
                            <td class="text-right tabular-nums">{{ $c->hidesBook() ? '—' : number_format((int) ($t->differing ?? 0)) }}</td>
                            <td><span class="badge {{ $c->standingBadge() }}">{{ $c->standingLabel() }}</span></td>
                            <td class="tabular-nums text-slate-600">{{ $c->count_date->format('d-m-Y') }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="8" class="py-10 text-center text-slate-500">No stock counts yet.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if ($counts->hasPages())<div class="border-t border-slate-200 px-5 py-3">{{ $counts->links() }}</div>@endif
    </div>
</div>

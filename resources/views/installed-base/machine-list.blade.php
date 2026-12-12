@php use App\Modules\InstalledBase\Models\InstalledMachine; @endphp
<div class="space-y-5">
    <div class="flex flex-wrap items-center justify-between gap-3">
        <div class="max-w-3xl">
            <h1 class="text-2xl font-semibold text-slate-900">Installed base</h1>
            <p class="mt-1 text-sm text-slate-500">The machines at customers’ sites — ours and other makes — with their warranty and CMC. The old clients to approach for a new machine.</p>
        </div>
        <div class="flex flex-wrap gap-2">
            @if ($canOffer)<a href="{{ route('installed-base.offers.index') }}" wire:navigate class="btn-secondary">Upgrade offers</a>@endif
            @if ($canCreate)<a href="{{ route('installed-base.machines.create') }}" wire:navigate class="btn-primary">Record a machine</a>@endif
        </div>
    </div>

    <x-status />

    <div class="grid gap-3 sm:grid-cols-3" aria-label="Installed base figures">
        <button type="button" wire:click="$set('show', 'in_service')" class="card px-4 py-3 text-left">
            <span class="block text-xs font-medium uppercase tracking-wide text-slate-500">In service</span>
            <span class="mt-1 block text-2xl font-semibold tabular-nums text-slate-900">{{ number_format($counts['in_service']) }}</span>
        </button>
        <button type="button" wire:click="$set('show', 'cover_ending')" class="card px-4 py-3 text-left">
            <span class="block text-xs font-medium uppercase tracking-wide text-slate-500">Warranty / CMC ending within {{ $days }} days</span>
            <span class="mt-1 block text-2xl font-semibold tabular-nums {{ $counts['cover_ending'] > 0 ? 'text-amber-700' : 'text-slate-900' }}">{{ number_format($counts['cover_ending']) }}</span>
        </button>
        <button type="button" wire:click="$set('show', 'old')" class="card px-4 py-3 text-left">
            <span class="block text-xs font-medium uppercase tracking-wide text-slate-500">{{ $years }} years old or more</span>
            <span class="mt-1 block text-2xl font-semibold tabular-nums text-slate-900">{{ number_format($counts['old']) }}</span>
        </button>
    </div>

    <div class="card">
        <div class="card-header flex-wrap">
            <x-filters :values="[$show === 'in_service' ? '' : $show, $branch]" id="machine-filters">
                <x-slot:primary>
                    <label for="ib-search" class="sr-only">Search</label>
                    <input id="ib-search" type="search" wire:model.live.debounce.300ms="search" placeholder="Machine, serial, make, customer…" class="input max-w-xs">
                </x-slot:primary>

                <label for="ib-show" class="sr-only">Show</label>
                <select id="ib-show" wire:model.live="show" class="input w-56">
                    <option value="in_service">In service</option>
                    <option value="cover_ending">Warranty / CMC ending within {{ $days }} days</option>
                    <option value="old">{{ $years }} years old or more</option>
                    <option value="left">Left service</option>
                    <option value="">Every machine</option>
                </select>
                <label for="ib-branch" class="sr-only">Branch</label>
                <select id="ib-branch" wire:model.live="branch" class="input w-44">
                    <option value="">All my branches</option>
                    @foreach ($branches as $id => $name)<option value="{{ $id }}">{{ $name }}</option>@endforeach
                </select>
            </x-filters>
        </div>
        <div class="table-wrap">
            <table class="data-table">
                <thead><tr><th>Machine</th><th>Customer</th><th>Installed</th><th>Warranty</th><th>CMC / AMC</th><th>State</th><th>Branch</th></tr></thead>
                <tbody>
                    @forelse ($machines as $m)
                        <tr wire:key="ib-{{ $m->id }}">
                            <td class="max-w-xs">
                                <a href="{{ route('installed-base.machines.show', $m) }}" wire:navigate class="font-medium text-brand-700 hover:underline">{{ $m->description }}</a>
                                <span class="block text-xs text-slate-500">{{ trim(($m->make ?? '').' '.($m->model ?? '')) ?: ($m->supplied_by_us ? 'Supplied by us' : '') }}{{ $m->serial_no ? ' · s/n '.$m->serial_no : '' }}</span>
                            </td>
                            <td class="max-w-xs"><span class="block truncate">{{ $m->customer?->name }}</span>@if ($m->department)<span class="text-xs text-slate-500">{{ $m->department }}</span>@endif</td>
                            <td class="tabular-nums">{{ $m->installed_on->format('M Y') }} <span class="block text-xs text-slate-500">{{ $m->ageYears(now()) }} yrs</span></td>
                            <td class="tabular-nums">{{ $m->warranty_until?->format('d-m-Y') ?? '—' }}</td>
                            <td class="tabular-nums">{{ $m->cover_kind === 'none' ? '—' : strtoupper($m->cover_kind).' '.$m->cover_until?->format('d-m-Y') }}</td>
                            <td><span class="badge {{ $m->inService() ? ($m->state === 'in_use' ? 'bg-emerald-100 text-emerald-800' : 'bg-amber-100 text-amber-800') : 'bg-slate-200 text-slate-700' }}">{{ InstalledMachine::STATES[$m->state] ?? $m->state }}</span></td>
                            <td>{{ $m->location?->name }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="7" class="py-10 text-center text-slate-500">No machines to show.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if ($machines->hasPages())<div class="border-t border-slate-200 px-5 py-3">{{ $machines->links() }}</div>@endif
    </div>
</div>

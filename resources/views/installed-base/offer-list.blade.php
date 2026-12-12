@php use App\Modules\InstalledBase\Models\UpgradeOffer; use App\Modules\Shared\Support\Format; @endphp
<div class="space-y-5">
    <div class="flex flex-wrap items-center justify-between gap-3">
        <div class="max-w-3xl">
            <h1 class="text-2xl font-semibold text-slate-900">Upgrade offers</h1>
            <p class="mt-1 text-sm text-slate-500">New machines for old clients, with a buyback of the machines they have. Approved before they are sent.</p>
        </div>
        <div class="flex flex-wrap gap-2">
            <a href="{{ route('installed-base.machines.index', ['show' => 'old']) }}" wire:navigate class="btn-secondary">Old machines to approach</a>
            @if ($canCreate)<a href="{{ route('installed-base.offers.create') }}" wire:navigate class="btn-primary">New offer</a>@endif
        </div>
    </div>

    <x-status />

    <div class="card">
        <div class="card-header flex-wrap">
            <x-filters :values="[$show === 'live' ? '' : $show, $branch]" id="offer-filters">
                <x-slot:primary>
                    <label for="uo-search" class="sr-only">Search</label>
                    <input id="uo-search" type="search" wire:model.live.debounce.300ms="search" placeholder="Number or customer…" class="input max-w-xs">
                </x-slot:primary>

                <label for="uo-show" class="sr-only">Show</label>
                <select id="uo-show" wire:model.live="show" class="input w-56">
                    <option value="live">Being made or sent</option>
                    <option value="to_collect">Accepted, old machines to collect</option>
                    @foreach (UpgradeOffer::STAGES as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach
                    <option value="">Every offer</option>
                </select>
                <label for="uo-branch" class="sr-only">Branch</label>
                <select id="uo-branch" wire:model.live="branch" class="input w-44">
                    <option value="">All my branches</option>
                    @foreach ($branches as $id => $name)<option value="{{ $id }}">{{ $name }}</option>@endforeach
                </select>
            </x-filters>
        </div>
        <div class="table-wrap">
            <table class="data-table">
                <thead><tr><th>Offer</th><th>Customer</th><th>Valid until</th><th>Stage</th><th class="text-right">New machines (₹)</th><th class="text-right">Buyback (₹)</th><th class="text-right">Net (₹)</th></tr></thead>
                <tbody>
                    @forelse ($offers as $o)
                        <tr wire:key="uo-{{ $o->id }}">
                            <td><a href="{{ route('installed-base.offers.show', $o) }}" wire:navigate class="font-mono text-xs font-medium text-brand-700 hover:underline">{{ $o->offer_number }}</a><span class="block text-xs text-slate-500">{{ $o->offer_date->format('d-m-Y') }} · {{ $o->owner?->name }}</span></td>
                            <td class="max-w-xs"><span class="block truncate">{{ $o->customer_name }}</span><span class="text-xs text-slate-500">{{ $o->location?->name }}</span></td>
                            <td class="tabular-nums">{{ $o->valid_until->format('d-m-Y') }}</td>
                            <td>
                                <span class="badge {{ match ($o->stage) { 'accepted' => 'bg-emerald-100 text-emerald-800', 'sent' => 'bg-indigo-100 text-indigo-800', 'open' => 'bg-sky-100 text-sky-800', default => 'bg-slate-200 text-slate-700' } }}">{{ UpgradeOffer::STAGES[$o->stage] ?? $o->stage }}</span>
                                @if ($o->stage === 'open')<span class="badge {{ $o->approval_status->badge() }}">{{ $o->approval_status->label() }}</span>@endif
                            </td>
                            <td class="text-right tabular-nums">{{ Format::number($o->grand_total, 0) }}</td>
                            <td class="text-right tabular-nums">{{ $o->buybacks_count ? Format::number($o->buyback_total, 0) : '—' }}</td>
                            <td class="text-right font-medium tabular-nums">{{ Format::number($o->net_payable, 0) }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="7" class="py-10 text-center text-slate-500">No offers to show.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if ($offers->hasPages())<div class="border-t border-slate-200 px-5 py-3">{{ $offers->links() }}</div>@endif
    </div>
</div>

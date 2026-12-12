@php use App\Modules\Shared\Support\Format; use App\Modules\Tenders\Models\Tender; @endphp
<div class="space-y-5">
    <div class="flex flex-wrap items-center justify-between gap-3">
        <div class="max-w-3xl">
            <h1 class="text-2xl font-semibold text-slate-900">Tenders</h1>
            <p class="mt-1 text-sm text-slate-500">Bids to government and private hospitals: find them, price them, get them approved, track the EMD and record the result.</p>
        </div>
        @if ($canCreate)<a href="{{ route('tenders.create') }}" wire:navigate class="btn-primary">New tender</a>@endif
    </div>

    <x-status />

    <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-5" aria-label="Tender figures">
        <button type="button" wire:click="$set('show', 'open')" class="card px-4 py-3 text-left">
            <span class="block text-xs font-medium uppercase tracking-wide text-slate-500">Open tenders</span>
            <span class="mt-1 block text-2xl font-semibold tabular-nums text-slate-900">{{ number_format($figures['open']) }}</span>
        </button>
        <button type="button" wire:click="$set('show', 'due_soon')" class="card px-4 py-3 text-left">
            <span class="block text-xs font-medium uppercase tracking-wide text-slate-500">Closing within 7 days</span>
            <span class="mt-1 block text-2xl font-semibold tabular-nums {{ $figures['due_soon'] > 0 ? 'text-amber-700' : 'text-slate-900' }}">{{ number_format($figures['due_soon']) }}</span>
        </button>
        <div class="card px-4 py-3">
            <span class="block text-xs font-medium uppercase tracking-wide text-slate-500">Under evaluation</span>
            <span class="mt-1 block text-2xl font-semibold tabular-nums text-slate-900">{{ number_format($figures['evaluating']) }}</span>
            <span class="block text-xs tabular-nums text-slate-500">₹ {{ Format::number($figures['evaluating_value'], 0) }} bid</span>
        </div>
        <button type="button" wire:click="$set('show', 'emd_out')" class="card px-4 py-3 text-left">
            <span class="block text-xs font-medium uppercase tracking-wide text-slate-500">EMD with buyers</span>
            <span class="mt-1 block text-2xl font-semibold tabular-nums text-slate-900">₹ {{ Format::number($figures['emd_value'], 0) }}</span>
            <span class="block text-xs tabular-nums text-slate-500">{{ $figures['emd_count'] }} {{ $figures['emd_count'] === 1 ? 'tender' : 'tenders' }}</span>
        </button>
        <div class="card px-4 py-3">
            <span class="block text-xs font-medium uppercase tracking-wide text-slate-500">Won in FY {{ $figures['fy_label'] }}</span>
            <span class="mt-1 block text-2xl font-semibold tabular-nums text-emerald-700">₹ {{ Format::number($figures['won_value'], 0) }}</span>
            <span class="block text-xs tabular-nums text-slate-500">{{ $figures['won'] }} won · {{ $figures['win_rate'] === null ? 'no results yet' : $figures['win_rate'].' % win rate' }}</span>
        </div>
    </div>

    <div class="card">
        <div class="card-header flex-wrap">
            <x-filters :values="[$show === 'open' ? '' : $show, $branch, $sector, $portal]" id="tender-filters">
                <x-slot:primary>
                    <label for="tn-search" class="sr-only">Search</label>
                    <input id="tn-search" type="search" wire:model.live.debounce.300ms="search" placeholder="Number, buyer, title, city…" class="input max-w-xs">
                </x-slot:primary>

                <label for="tn-show" class="sr-only">Show</label>
                <select id="tn-show" wire:model.live="show" class="input w-52">
                    <option value="open">Open tenders</option>
                    <option value="due_soon">Closing within 7 days</option>
                    <option value="emd_out">EMD with buyers</option>
                    <option value="emd_claim">EMD to claim back (result known)</option>
                    <option value="">Every tender</option>
                    @foreach ($stages as $s)<option value="{{ $s->value }}">{{ $s->label() }}</option>@endforeach
                </select>
                <label for="tn-branch" class="sr-only">Branch</label>
                <select id="tn-branch" wire:model.live="branch" class="input w-44">
                    <option value="">All my branches</option>
                    @foreach ($branches as $id => $name)<option value="{{ $id }}">{{ $name }}</option>@endforeach
                </select>
                <label for="tn-sector" class="sr-only">Buyer</label>
                <select id="tn-sector" wire:model.live="sector" class="input w-40">
                    <option value="">Any buyer</option>
                    <option value="government">Government</option>
                    <option value="private">Private</option>
                </select>
                <label for="tn-portal" class="sr-only">Portal</label>
                <select id="tn-portal" wire:model.live="portal" class="input w-48">
                    <option value="">Any portal</option>
                    @foreach (Tender::PORTALS as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach
                </select>
            </x-filters>
        </div>
        <div class="table-wrap">
            <table class="data-table">
                <thead><tr><th>Tender</th><th>Buyer</th><th>Closes</th><th>Branch</th><th>Stage</th><th class="text-right">Bid (₹)</th><th>EMD</th></tr></thead>
                <tbody>
                    @forelse ($tenders as $t)
                        <tr wire:key="tn-{{ $t->id }}">
                            <td class="max-w-xs">
                                <a href="{{ route('tenders.show', $t) }}" wire:navigate class="font-mono text-xs font-medium text-brand-700 hover:underline">{{ $t->tender_number }}</a>
                                <span class="block truncate text-sm text-slate-700">{{ $t->title }}</span>
                            </td>
                            <td class="max-w-xs">
                                <span class="block truncate">{{ $t->buyer_name }}</span>
                                <span class="text-xs text-slate-500">{{ $t->isGovernment() ? 'Government' : 'Private' }}{{ $t->buyer_city ? ' · '.$t->buyer_city : '' }}</span>
                            </td>
                            <td class="tabular-nums">
                                {{ $t->due_at->format('d-m-Y H:i') }}
                                @if ($t->stage->isBeforeSubmission() && $t->due_at->isFuture() && $t->due_at->lessThan(now()->addDays(3)))
                                    <span class="badge bg-amber-100 text-amber-800">{{ $t->due_at->diffForHumans(['parts' => 1]) }}</span>
                                @endif
                            </td>
                            <td>{{ $t->location?->name }}</td>
                            <td>
                                <span class="badge {{ $t->stage->badge() }}">{{ $t->stage->label() }}</span>
                                @if ($t->stage->isBeforeSubmission()) <span class="badge {{ $t->approval_status->badge() }}">{{ $t->approval_status->label() }}</span> @endif
                                @if ($t->our_rank) <span class="text-xs text-slate-500">L{{ $t->our_rank }}</span> @endif
                            </td>
                            <td class="text-right tabular-nums">{{ Format::number($t->bid_total, 0) }}</td>
                            <td class="text-xs">
                                @if ($t->emd_state === 'none') <span class="text-slate-400">—</span>
                                @else {{ Tender::EMD_STATES[$t->emd_state] ?? $t->emd_state }}<span class="block tabular-nums text-slate-500">₹ {{ Format::number($t->emd_amount, 0) }}</span>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="7" class="py-10 text-center text-slate-500">No tenders to show.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if ($tenders->hasPages())<div class="border-t border-slate-200 px-5 py-3">{{ $tenders->links() }}</div>@endif
    </div>
</div>

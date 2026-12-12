@php use App\Modules\InstalledBase\Models\InstalledMachine; use App\Modules\InstalledBase\Models\UpgradeOffer; use App\Modules\Shared\Support\Format; @endphp
<div class="mx-auto max-w-5xl space-y-5">
    <div class="flex flex-wrap items-start justify-between gap-3">
        <div class="min-w-0">
            <p class="text-sm text-slate-500"><a href="{{ route('installed-base.machines.index') }}" wire:navigate class="hover:text-brand-700">Installed base</a> › {{ $machine->customer?->name }}</p>
            <h1 class="mt-1 text-2xl font-semibold text-slate-900">{{ $machine->description }}</h1>
            <div class="mt-2 flex flex-wrap items-center gap-2 text-sm">
                <span class="badge {{ $machine->inService() ? ($machine->state === 'in_use' ? 'bg-emerald-100 text-emerald-800' : 'bg-amber-100 text-amber-800') : 'bg-slate-200 text-slate-700' }}">{{ InstalledMachine::STATES[$machine->state] ?? $machine->state }}</span>
                @if ($machine->supplied_by_us)<span class="badge bg-sky-100 text-sky-800">Supplied by us</span>@endif
                <span class="text-slate-600">{{ $machine->ageYears(now()) }} years old</span>
            </div>
        </div>
        <div class="flex flex-wrap gap-2">
            @if ($canOffer)<a href="{{ route('installed-base.offers.create', ['customer' => $machine->customer_ledger_id, 'machine' => $machine->id]) }}" wire:navigate class="btn-primary">Make an upgrade offer</a>@endif
            @if ($canEdit)
                <a href="{{ route('installed-base.machines.edit', $machine) }}" wire:navigate class="btn-secondary">Correct</a>
                @if ($machine->state === 'in_use')<button type="button" wire:click="startChange('not_working')" class="btn-secondary">Not working…</button>@else<button type="button" wire:click="startChange('in_use')" class="btn-secondary">Working again…</button>@endif
                <button type="button" wire:click="startChange('replaced')" class="btn-ghost text-rose-600">Replaced…</button>
                <button type="button" wire:click="startChange('scrapped')" class="btn-ghost text-rose-600">Scrapped…</button>
            @endif
        </div>
    </div>

    <x-status />
    @error('form')<div class="rounded-lg border border-rose-200 bg-rose-50 px-3 py-2 text-sm text-rose-700" role="alert">{{ $message }}</div>@enderror

    @if (! $machine->inService())
        <div class="rounded-lg border border-slate-200 bg-slate-50 px-3 py-2 text-sm text-slate-700">{{ InstalledMachine::STATES[$machine->state] }} on {{ $machine->retired_on?->format('d-m-Y') }}: {{ $machine->retired_note }}</div>
    @endif

    <div class="grid gap-5 lg:grid-cols-3">
        <section class="card lg:col-span-2" aria-labelledby="s-facts">
            <div class="card-header"><h2 id="s-facts" class="text-sm font-semibold text-slate-900">The machine</h2></div>
            <dl class="card-body grid gap-x-6 gap-y-3 text-sm sm:grid-cols-2">
                <div><dt class="text-slate-500">Customer</dt><dd class="text-slate-900">{{ $machine->customer?->name }}@if ($machine->department)<span class="block text-xs text-slate-500">{{ $machine->department }}</span>@endif</dd></div>
                <div><dt class="text-slate-500">Branch</dt><dd>{{ $machine->location?->name }}</dd></div>
                <div><dt class="text-slate-500">Our product</dt><dd>{{ $machine->item ? trim($machine->item->code.' · '.$machine->item->name) : '— (another make)' }}</dd></div>
                <div><dt class="text-slate-500">Make · model</dt><dd>{{ trim(($machine->make ?? '').' '.($machine->model ?? '')) ?: '—' }}</dd></div>
                <div><dt class="text-slate-500">Serial number</dt><dd class="font-mono text-xs">{{ $machine->serial_no ?? '—' }}</dd></div>
                <div><dt class="text-slate-500">Installed</dt><dd class="tabular-nums">{{ $machine->installed_on->format('d-m-Y') }}</dd></div>
                <div><dt class="text-slate-500">Price paid</dt><dd class="tabular-nums">{{ $machine->purchase_value === null ? '—' : '₹ '.Format::number($machine->purchase_value, 2) }}</dd></div>
                <div><dt class="text-slate-500">Warranty until</dt><dd class="tabular-nums">{{ $machine->warranty_until?->format('d-m-Y') ?? '—' }}</dd></div>
                <div><dt class="text-slate-500">Contract</dt><dd>{{ InstalledMachine::COVER_KINDS[$machine->cover_kind] ?? $machine->cover_kind }}{{ $machine->cover_kind !== 'none' && $machine->cover_until ? ' until '.$machine->cover_until->format('d-m-Y') : '' }}</dd></div>
                @if ($machine->remarks)<div class="sm:col-span-2"><dt class="text-slate-500">Remarks</dt><dd class="whitespace-pre-line">{{ $machine->remarks }}</dd></div>@endif
            </dl>
        </section>

        @if ($valuation !== null)
            <section class="card" aria-labelledby="s-value">
                <div class="card-header"><h2 id="s-value" class="text-sm font-semibold text-slate-900">Buyback today (suggested)</h2></div>
                <div class="card-body space-y-2 text-sm">
                    @if ($valuation['b']['value'] === null)
                        <p class="text-slate-600">No suggestion: neither the price paid nor a list rate of the same product is known. A value can still be offered, with a reason.</p>
                    @else
                        <p><span class="text-slate-500">In good condition (B):</span> <span class="font-semibold tabular-nums">₹ {{ Format::number($valuation['b']['value'], 0) }}</span></p>
                        <p><span class="text-slate-500">Not working:</span> <span class="tabular-nums">₹ {{ Format::number($valuation['dead']['value'], 0) }}</span></p>
                        <p class="text-xs text-slate-500">{{ $valuation['b']['residual_percent'] }} % of {{ $valuation['b']['base_source'] === 'paid' ? 'the price paid' : 'today’s list rate' }} (₹ {{ Format::number($valuation['b']['base'], 0) }}) for its age, then by condition.</p>
                    @endif
                </div>
            </section>
        @endif
    </div>

    <section class="card" aria-labelledby="s-offers">
        <div class="card-header"><h2 id="s-offers" class="text-sm font-semibold text-slate-900">Upgrade offers</h2></div>
        @if ($offers->isEmpty())
            <p class="px-5 py-4 text-sm text-slate-500">Not on any offer yet.</p>
        @else
            <ul class="divide-y divide-slate-100 text-sm">
                @foreach ($offers as $o)
                    <li class="flex flex-wrap justify-between gap-2 px-5 py-2.5" wire:key="mo-{{ $o->id }}">
                        <span><a href="{{ route('installed-base.offers.show', $o->id) }}" wire:navigate class="font-mono text-xs font-medium text-brand-700 hover:underline">{{ $o->offer_number }}</a> · {{ UpgradeOffer::STAGES[$o->stage] ?? $o->stage }}</span>
                        <span class="tabular-nums text-slate-600">{{ $o->offer_date->format('d-m-Y') }} · buyback ₹ {{ Format::number($o->buyback_total, 0) }}</span>
                    </li>
                @endforeach
            </ul>
        @endif
    </section>

    <livewire:documents.panel type="installed_machine" :id="$machine->id" :key="'docs-im-'.$machine->id" />

    @if ($history->isNotEmpty())
        <section class="card" aria-labelledby="s-hist">
            <div class="card-header"><h2 id="s-hist" class="text-sm font-semibold text-slate-900">History</h2></div>
            <ul class="divide-y divide-slate-100 text-sm">
                @foreach ($history as $entry)
                    <li class="flex justify-between gap-3 px-5 py-2" wire:key="h-{{ $entry->id }}"><span>{{ str_replace('_', ' ', ucfirst((string) ($entry->event ?? $entry->description))) }} · {{ $entry->causer?->name ?? 'System' }}</span><span class="tabular-nums text-xs text-slate-500">{{ $entry->created_at?->format('d-m-Y H:i') }}</span></li>
                @endforeach
            </ul>
        </section>
    @endif

    @if ($changing !== '')
        <div class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto bg-slate-900/50 p-4 sm:p-8" role="dialog" aria-modal="true" aria-labelledby="c-title">
            <form wire:submit="confirmChange" class="card w-full max-w-lg" novalidate>
                <div class="card-header"><h2 id="c-title" class="text-sm font-semibold text-slate-900">{{ InstalledMachine::STATES[$changing] ?? $changing }}</h2></div>
                <div class="card-body space-y-3">
                    @if (in_array($changing, ['replaced', 'scrapped'], true))
                        <p class="text-sm text-slate-600">It leaves service for good. A machine we take back against a new one is recorded on its upgrade offer instead.</p>
                        <div><label for="c-on" class="label">On</label><input id="c-on" type="date" wire:model="onDate" class="input max-w-xs">@error('on')<p class="error">{{ $message }}</p>@enderror</div>
                    @endif
                    <div><label for="c-note" class="label">{{ in_array($changing, ['replaced', 'scrapped'], true) ? 'What happened?' : 'Note (optional)' }}</label><textarea id="c-note" rows="2" wire:model="note" class="input" maxlength="300"></textarea>@error('note')<p class="error">{{ $message }}</p>@enderror</div>
                </div>
                <div class="flex justify-end gap-3 border-t border-slate-200 px-5 py-3">
                    <button type="button" wire:click="dismiss" class="btn-secondary">Back</button>
                    <button type="submit" class="btn-primary">Save</button>
                </div>
            </form>
        </div>
    @endif
</div>

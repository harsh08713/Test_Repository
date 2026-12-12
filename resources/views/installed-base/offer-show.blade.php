@php use App\Modules\InstalledBase\Models\UpgradeOffer; use App\Modules\InstalledBase\Models\UpgradeOfferBuyback; use App\Modules\Shared\Support\Format; $qty = fn ($v) => rtrim(rtrim((string) $v, '0'), '.') ?: '0'; @endphp
<div class="mx-auto max-w-5xl space-y-5">
    <div class="flex flex-wrap items-start justify-between gap-3">
        <div class="min-w-0">
            <p class="text-sm text-slate-500"><a href="{{ route('installed-base.offers.index') }}" wire:navigate class="hover:text-brand-700">Upgrade offers</a> › {{ $offer->location?->name }}</p>
            <h1 class="mt-1 text-2xl font-semibold text-slate-900">Upgrade offer <span class="font-mono">{{ $offer->offer_number }}</span></h1>
            <p class="mt-1 text-sm text-slate-700">{{ $offer->customer_name }}</p>
            <div class="mt-2 flex flex-wrap items-center gap-2 text-sm" data-testid="offer-stage">
                <span class="badge {{ match ($offer->stage) { 'accepted' => 'bg-emerald-100 text-emerald-800', 'sent' => 'bg-indigo-100 text-indigo-800', 'open' => 'bg-sky-100 text-sky-800', default => 'bg-slate-200 text-slate-700' } }}">{{ UpgradeOffer::STAGES[$offer->stage] ?? $offer->stage }}</span>
                <span class="badge {{ $offer->approval_status->badge() }}">{{ $offer->approval_status->label() }}</span>
                <span class="tabular-nums text-slate-600">{{ $offer->offer_date->format('d-m-Y') }} · valid until {{ $offer->valid_until->format('d-m-Y') }} · {{ $offer->owner?->name }}</span>
            </div>
        </div>
        <div class="flex flex-wrap gap-2">
            <a href="{{ route('installed-base.offers.pdf', $offer) }}" class="btn-secondary" data-testid="offer-pdf">Offer PDF</a>
            @if ($canEdit)<a href="{{ route('installed-base.offers.edit', $offer) }}" wire:navigate class="btn-secondary">Change</a>@endif
            @if ($canWork && $offer->stage === 'open' && $offer->isApproved())<button type="button" wire:click="sendOffer" class="btn-primary">Mark as sent</button>@endif
            @if ($canWork && $offer->stage === 'sent')
                <button type="button" wire:click="startAnswer('accept')" class="btn-primary">Accepted…</button>
                <button type="button" wire:click="startAnswer('decline')" class="btn-secondary">Declined…</button>
            @endif
            @if ($canWork && in_array($offer->stage, ['open', 'sent'], true) && ! $offer->isPendingApproval())<button type="button" wire:click="startAnswer('cancel')" class="btn-ghost text-rose-600">Cancel it…</button>@endif
            @if ($canWork && $offer->stage === 'accepted' && $offer->lead_id === null && auth()->user()->can('lead.create'))<button type="button" wire:click="enquiry" class="btn-secondary">Make the enquiry</button>@endif
        </div>
    </div>

    <x-status />
    @error('work')<div class="rounded-lg border border-rose-200 bg-rose-50 px-3 py-2 text-sm text-rose-700" role="alert">{{ $message }}</div>@enderror

    @if (in_array($offer->stage, ['accepted', 'declined', 'expired', 'cancelled'], true) && ($offer->answer_note || $offer->answered_at))
        <div class="rounded-lg border border-slate-200 bg-slate-50 px-3 py-2 text-sm text-slate-700">{{ UpgradeOffer::STAGES[$offer->stage] }} on {{ $offer->answered_at?->format('d-m-Y') }}{{ $offer->answer_note ? ': '.$offer->answer_note : '' }}
            @if ($offer->lead && $leadVisible) · enquiry <a href="{{ route('crm.leads.show', $offer->lead) }}" wire:navigate class="font-mono text-xs text-brand-700 hover:underline">{{ $offer->lead->lead_number }}</a>@endif
        </div>
    @endif

    <section class="card" aria-labelledby="s-new">
        <div class="card-header"><h2 id="s-new" class="text-sm font-semibold text-slate-900">New machines</h2></div>
        <div class="table-wrap">
            <table class="data-table">
                <thead><tr><th>#</th><th>Item</th><th class="text-right">Quantity</th><th class="text-right">Rate (₹)</th><th class="text-right">GST %</th><th class="text-right">Amount with GST (₹)</th></tr></thead>
                <tbody>
                    @foreach ($offer->items as $line)
                        <tr wire:key="ol-{{ $line->id }}">
                            <td class="tabular-nums text-slate-500">{{ $line->line_no }}</td>
                            <td class="font-medium text-slate-900">{{ $line->item_name }}@if ($line->isOverridden())<span class="block text-xs font-normal text-amber-700">Special rate (list ₹ {{ Format::number($line->list_rate, 2) }}): {{ $line->rate_reason }}</span>@endif</td>
                            <td class="text-right tabular-nums">{{ $qty($line->quantity) }} {{ $line->unit?->code }}</td>
                            <td class="text-right tabular-nums">{{ Format::number($line->rate, 2) }}</td>
                            <td class="text-right tabular-nums">{{ $qty($line->gst_rate) }}</td>
                            <td class="text-right tabular-nums">{{ Format::number($line->total, 2) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </section>

    <section class="card" aria-labelledby="s-bb">
        <div class="card-header"><h2 id="s-bb" class="text-sm font-semibold text-slate-900">Buyback of old machines</h2></div>
        @if ($offer->buybacks->isEmpty())
            <p class="px-5 py-4 text-sm text-slate-500">No buyback on this offer.</p>
        @else
            <ul class="divide-y divide-slate-100 text-sm">
                @foreach ($offer->buybacks as $b)
                    <li class="flex flex-wrap items-start justify-between gap-3 px-5 py-3" wire:key="ob-{{ $b->id }}">
                        <span class="min-w-0">
                            <a href="{{ route('installed-base.machines.show', $b->installed_machine_id) }}" wire:navigate class="font-medium text-brand-700 hover:underline">{{ $b->description }}</a>
                            <span class="block text-xs text-slate-500">{{ $b->age_years }} years · {{ UpgradeOfferBuyback::CONDITIONS[$b->condition] ?? $b->condition }} · suggested {{ $b->suggested_value === null ? 'none' : '₹ '.Format::number($b->suggested_value, 0) }}</span>
                            @if ($b->value_reason)<span class="block text-xs text-amber-700">Why this value: {{ $b->value_reason }}</span>@endif
                            @if ($b->picked_up_on)<span class="block text-xs text-emerald-700">Collected {{ $b->picked_up_on->format('d-m-Y') }}{{ $b->picked_up_note ? ' — '.$b->picked_up_note : '' }}</span>@endif
                        </span>
                        <span class="flex shrink-0 items-center gap-3">
                            <span class="font-semibold tabular-nums">₹ {{ Format::number($b->buyback_value, 2) }}</span>
                            @if ($canWork && $offer->stage === 'accepted' && $b->picked_up_on === null)<button type="button" wire:click="startCollect({{ $b->id }})" class="btn-secondary btn-sm">Collected…</button>@endif
                        </span>
                    </li>
                @endforeach
            </ul>
        @endif
    </section>

    <section class="card" aria-labelledby="s-total">
        <div class="card-header"><h2 id="s-total" class="text-sm font-semibold text-slate-900">What the customer pays</h2></div>
        <dl class="card-body space-y-1 text-sm">
            <div class="flex justify-between gap-2"><dt class="text-slate-600">New machines before GST</dt><dd class="tabular-nums">₹ {{ Format::number($offer->taxable_value, 2) }}</dd></div>
            <div class="flex justify-between gap-2"><dt class="text-slate-600">GST ({{ $offer->supply_type === 'inter' ? 'IGST' : 'CGST + SGST' }})</dt><dd class="tabular-nums">₹ {{ Format::number($offer->tax_amount, 2) }}</dd></div>
            <div class="flex justify-between gap-2 font-medium"><dt>New machines with GST</dt><dd class="tabular-nums">₹ {{ Format::number($offer->grand_total, 2) }}</dd></div>
            <div class="flex justify-between gap-2 text-emerald-700"><dt>Less: buyback</dt><dd class="tabular-nums">− ₹ {{ Format::number($offer->buyback_total, 2) }}</dd></div>
            <div class="flex justify-between gap-2 border-t border-slate-200 pt-1 text-base font-semibold text-slate-900"><dt>Net payable</dt><dd class="tabular-nums">₹ {{ Format::number($offer->net_payable, 2) }}</dd></div>
        </dl>
        @if ($offer->terms)<p class="whitespace-pre-line border-t border-slate-100 px-5 py-3 text-xs text-slate-600">{{ $offer->terms }}</p>@endif
    </section>

    <livewire:shared.approval-panel type="upgrade_offer" :id="$offer->id" :key="'ap-'.$offer->id" />

    <livewire:documents.panel type="upgrade_offer" :id="$offer->id" :key="'docs-uo-'.$offer->id" />

    @if ($history->isNotEmpty())
        <section class="card" aria-labelledby="s-hist">
            <div class="card-header"><h2 id="s-hist" class="text-sm font-semibold text-slate-900">Audit trail</h2></div>
            <ul class="divide-y divide-slate-100 text-sm">
                @foreach ($history as $entry)
                    <li class="flex justify-between gap-3 px-5 py-2" wire:key="h-{{ $entry->id }}"><span>{{ str_replace('_', ' ', ucfirst((string) ($entry->event ?? $entry->description))) }} · {{ $entry->causer?->name ?? 'System' }}</span><span class="tabular-nums text-xs text-slate-500">{{ $entry->created_at?->format('d-m-Y H:i') }}</span></li>
                @endforeach
            </ul>
        </section>
    @endif

    @if ($answering !== '')
        <div class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto bg-slate-900/50 p-4 sm:p-8" role="dialog" aria-modal="true" aria-labelledby="a-title">
            <form wire:submit="confirmAnswer" class="card w-full max-w-lg" novalidate>
                <div class="card-header"><h2 id="a-title" class="text-sm font-semibold text-slate-900">{{ ['accept' => 'The customer accepted', 'decline' => 'The customer declined', 'cancel' => 'Cancel the offer'][$answering] }}</h2></div>
                <div class="card-body space-y-3">
                    <div><label for="a-note" class="label">{{ $answering === 'accept' ? 'Note (optional)' : 'Why?' }}</label><textarea id="a-note" rows="2" wire:model="note" class="input" maxlength="500"></textarea>@error('note')<p class="error">{{ $message }}</p>@enderror</div>
                    @if ($answering === 'accept' && auth()->user()->can('lead.create'))
                        <label class="flex min-h-7 items-center gap-2 text-sm"><input type="checkbox" wire:model="makeEnquiry"> Make an enquiry for the sales team (the new machines at the offered rates)</label>
                    @endif
                </div>
                <div class="flex justify-end gap-3 border-t border-slate-200 px-5 py-3">
                    <button type="button" wire:click="dismiss" class="btn-secondary">Back</button>
                    <button type="submit" class="btn-primary">Save</button>
                </div>
            </form>
        </div>
    @endif

    @if ($collecting !== 0)
        <div class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto bg-slate-900/50 p-4 sm:p-8" role="dialog" aria-modal="true" aria-labelledby="c-title">
            <form wire:submit="confirmCollect" class="card w-full max-w-lg" novalidate>
                <div class="card-header"><h2 id="c-title" class="text-sm font-semibold text-slate-900">Old machine collected</h2></div>
                <div class="card-body space-y-3">
                    <p class="text-sm text-slate-600">It leaves the customer’s installed base as bought back.</p>
                    <div><label for="c-on" class="label">Collected on</label><input id="c-on" type="date" wire:model="collectedOn" class="input max-w-xs">@error('on')<p class="error">{{ $message }}</p>@enderror</div>
                    <div><label for="c-note" class="label">Note (optional)</label><input id="c-note" type="text" wire:model="note" class="input" maxlength="300">@error('note')<p class="error">{{ $message }}</p>@enderror</div>
                </div>
                <div class="flex justify-end gap-3 border-t border-slate-200 px-5 py-3">
                    <button type="button" wire:click="dismiss" class="btn-secondary">Back</button>
                    <button type="submit" class="btn-primary">Save</button>
                </div>
            </form>
        </div>
    @endif
</div>

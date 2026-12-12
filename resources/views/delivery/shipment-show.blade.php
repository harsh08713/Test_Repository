@php use App\Modules\Delivery\Models\Carrier; use App\Modules\Delivery\Models\Shipment; use App\Modules\Shared\Support\Format; @endphp
<div class="mx-auto max-w-5xl space-y-5">
    <div class="flex flex-wrap items-start justify-between gap-3">
        <div class="min-w-0">
            <p class="text-sm text-slate-500"><a href="{{ route('delivery.shipments.index') }}" wire:navigate class="hover:text-brand-700">Deliveries</a> › {{ $shipment->location?->name }}</p>
            <h1 class="mt-1 text-2xl font-semibold text-slate-900">Shipment <span class="font-mono">{{ $shipment->shipment_number }}</span></h1>
            <div class="mt-2 flex flex-wrap items-center gap-2 text-sm">
                <x-delivery-status :status="$shipment->status" data-testid="shipment-status" />
                @if ($daysLate > 0)<span class="badge bg-rose-100 text-rose-800">{{ $daysLate }} {{ $daysLate === 1 ? 'day' : 'days' }} late</span>@endif
                <span class="text-slate-600">to {{ $shipment->customer_name }} · invoice
                    @if ($canSeeInvoice)<a href="{{ route('sales.invoices.show', $shipment->sales_invoice_id) }}" wire:navigate class="font-mono text-xs text-brand-700 hover:underline">{{ $shipment->invoice?->invoice_number }}</a>@else<span class="font-mono text-xs">{{ $shipment->invoice?->invoice_number }}</span>@endif
                    · promised by {{ $shipment->promised_by->format('d-m-Y') }}</span>
            </div>
        </div>
        <div class="flex flex-wrap gap-2">
            @if ($trackingLink)<a href="{{ $trackingLink }}" target="_blank" rel="noopener noreferrer" class="btn-secondary" data-testid="tracking-link">Track on {{ $shipment->carrier?->name }}</a>@endif
            <a href="{{ route('delivery.shipments.label', $shipment) }}" class="btn-secondary" data-testid="shipment-label">Labels PDF</a>
            @if ($canEdit)<a href="{{ route('delivery.shipments.edit', $shipment) }}" wire:navigate class="btn-secondary">Correct</a>@endif
            @if ($canCancel)<button type="button" wire:click="askCancel" class="btn-ghost text-rose-600">Cancel it…</button>@endif
        </div>
    </div>

    <x-status />
    @error('workflow')<div class="rounded-lg border border-rose-200 bg-rose-50 px-3 py-2 text-sm text-rose-700" role="alert">{{ $message }}</div>@enderror

    @if ($shipment->status === 'delivered')
        <div class="rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-900" data-testid="delivered-summary">
            Delivered {{ $shipment->delivered_at?->format('d-m-Y H:i') }}{{ $shipment->received_by ? ', received by '.$shipment->received_by : '' }}{{ $deliveryEvent?->location ? ' at '.$deliveryEvent->location : '' }}.
            @if ($took) Took {{ $took }} from dispatch. @endif
            {{ $onTime === true ? 'On time.' : ($onTime === false ? 'Late: after the promised date.' : '') }}
            @if ($deliveryEvent?->mapLink())
                <a href="{{ $deliveryEvent->mapLink() }}" target="_blank" rel="noopener noreferrer" class="font-medium text-emerald-800 underline">Where the phone was</a>{{ $deliveryEvent->accuracy_m ? ' (±'.$deliveryEvent->accuracy_m.' m)' : '' }}
            @endif
        </div>
    @elseif ($shipment->status === 'cancelled')
        <div class="rounded-lg border border-slate-200 bg-slate-50 px-3 py-2 text-sm text-slate-700">Cancelled: {{ $shipment->cancel_reason }}</div>
    @endif

    <div class="grid gap-5 md:grid-cols-2">
        <section class="card" aria-labelledby="s-to">
            <div class="card-header"><h2 id="s-to" class="text-sm font-semibold text-slate-900">Delivered to</h2></div>
            <div class="card-body space-y-1 text-sm text-slate-700">
                <p class="font-medium text-slate-900">{{ $shipment->customer_name }}</p>
                @foreach ($shipment->addressLines() as $line)<p>{{ $line }}</p>@endforeach
                @if ($shipment->contact_name || $shipment->contact_phone)
                    <p class="pt-1">{{ $shipment->contact_name }} @if ($shipment->contact_phone)<a href="tel:{{ $shipment->contact_phone }}" class="text-brand-700 hover:underline">{{ $shipment->contact_phone }}</a>@endif</p>
                @endif
            </div>
        </section>
        <section class="card" aria-labelledby="s-by">
            <div class="card-header"><h2 id="s-by" class="text-sm font-semibold text-slate-900">Carried by</h2></div>
            <dl class="card-body grid grid-cols-2 gap-x-4 gap-y-2 text-sm">
                <div><dt class="text-xs text-slate-500">Carrier</dt><dd>{{ $shipment->carrier?->name }} <span class="text-xs text-slate-500">· {{ Carrier::KINDS[$shipment->carrier?->kind] ?? '' }}</span></dd></div>
                <div><dt class="text-xs text-slate-500">Tracking number</dt><dd class="font-mono">{{ $shipment->tracking_number ?? '—' }}</dd></div>
                @if ($shipment->vehicle_number || $shipment->driver_name)
                    <div><dt class="text-xs text-slate-500">Vehicle</dt><dd>{{ $shipment->vehicle_number ?? '—' }}</dd></div>
                    <div><dt class="text-xs text-slate-500">Driver</dt><dd>{{ $shipment->driver?->name ?? $shipment->driver_name }}{{ $shipment->driver_phone ? ' · '.$shipment->driver_phone : '' }}</dd></div>
                @endif
                <div><dt class="text-xs text-slate-500">Packages · weight</dt><dd class="tabular-nums">{{ $shipment->packages }}{{ $shipment->weight_kg ? ' · '.rtrim(rtrim((string) $shipment->weight_kg, '0'), '.').' kg' : '' }}</dd></div>
                <div><dt class="text-xs text-slate-500">Value · freight</dt><dd class="tabular-nums">₹ {{ Format::number($shipment->declared_value, 2) }}{{ $shipment->freight_amount !== null ? ' · ₹ '.Format::number($shipment->freight_amount, 2) : '' }}</dd></div>
            </dl>
        </section>
    </div>

    <section class="card" aria-labelledby="s-journey">
        <div class="card-header"><h2 id="s-journey" class="text-sm font-semibold text-slate-900">Journey</h2></div>
        <ol class="divide-y divide-slate-100 text-sm" data-testid="shipment-journey">
            @foreach ($shipment->events->reverse() as $e)
                <li class="flex flex-wrap items-start justify-between gap-2 px-5 py-2.5" wire:key="ev-{{ $e->id }}">
                    <div class="min-w-0">
                        <x-delivery-status :status="$e->status" />
                        @if ($e->location)<span class="text-slate-700">{{ $e->location }}</span>@endif
                        @if ($e->received_by)<span class="text-slate-700">· received by {{ $e->received_by }}</span>@endif
                        @if ($e->remarks)<span class="block text-xs text-slate-500">{{ $e->remarks }}</span>@endif
                        <span class="block text-xs text-slate-400">{{ $e->source === 'app' ? 'from the phone' : 'recorded' }} by {{ $e->recorder?->name ?? 'System' }}@if ($e->mapLink()) · <a href="{{ $e->mapLink() }}" target="_blank" rel="noopener noreferrer" class="text-brand-700 hover:underline">position</a>@endif</span>
                    </div>
                    <span class="tabular-nums text-xs text-slate-500">{{ $e->occurred_at->format('d-m-Y H:i') }}</span>
                </li>
            @endforeach
        </ol>
    </section>

    @if ($canTrack)
        <section class="card" aria-labelledby="s-step">
            <div class="card-header"><h2 id="s-step" class="text-sm font-semibold text-slate-900">Record what happened next</h2></div>
            <form wire:submit="recordStep" class="card-body grid gap-4 sm:grid-cols-2" novalidate>
                <div>
                    <label for="st-status" class="label">What happened</label>
                    <select id="st-status" wire:model.live="step.status" class="input">
                        <option value="">Choose…</option>
                        @foreach ($steps as $value => $label)<option value="{{ $value }}">{{ $label }}</option>@endforeach
                    </select>
                    @error('step.status')<p class="error">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label for="st-at" class="label">When</label>
                    <input id="st-at" type="datetime-local" wire:model="step.occurred_at" class="input">
                    @error('step.occurred_at')<p class="error">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label for="st-loc" class="label">Where <span class="font-normal text-slate-500">(hub, city)</span></label>
                    <input id="st-loc" type="text" wire:model="step.location" class="input" maxlength="150" autocomplete="off">
                    @error('step.location')<p class="error">{{ $message }}</p>@enderror
                </div>
                @if (($step['status'] ?? '') === 'delivered')
                    <div>
                        <label for="st-rcv" class="label">Received by</label>
                        <input id="st-rcv" type="text" wire:model="step.received_by" class="input" maxlength="150" autocomplete="off">
                        @error('step.received_by')<p class="error">{{ $message }}</p>@enderror
                    </div>
                @endif
                <div class="sm:col-span-2">
                    <label for="st-rem" class="label">Note</label>
                    <input id="st-rem" type="text" wire:model="step.remarks" class="input" maxlength="300" autocomplete="off" placeholder="{{ in_array($step['status'] ?? '', ['failed_attempt', 'returned', 'lost'], true) ? 'Say what happened' : '' }}">
                    @error('step.remarks')<p class="error">{{ $message }}</p>@enderror
                </div>
                <div class="flex justify-end sm:col-span-2">
                    <button type="submit" class="btn-primary" wire:loading.attr="disabled">Record it</button>
                </div>
            </form>
        </section>
    @endif

    <livewire:documents.panel type="shipment" :id="$shipment->id" :key="'docs-'.$shipment->id" />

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

    @if ($cancelling)
        <div class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto bg-slate-900/50 p-4 sm:p-8" role="dialog" aria-modal="true" aria-labelledby="c-title">
            <form wire:submit="confirmCancel" class="card w-full max-w-lg" novalidate>
                <div class="card-header"><h2 id="c-title" class="text-sm font-semibold text-slate-900">Cancel shipment {{ $shipment->shipment_number }}</h2></div>
                <div class="card-body">
                    <label for="c-reason" class="label">Why?</label>
                    <textarea id="c-reason" rows="3" wire:model="cancelReason" class="input" maxlength="300"></textarea>
                    @error('reason')<p class="error">{{ $message }}</p>@enderror
                </div>
                <div class="flex justify-end gap-3 border-t border-slate-200 px-5 py-3">
                    <button type="button" wire:click="dismiss" class="btn-secondary">Keep it</button>
                    <button type="submit" class="btn-primary">Cancel it</button>
                </div>
            </form>
        </div>
    @endif
</div>

@php use App\Modules\Delivery\Models\Shipment; @endphp
<div class="mx-auto max-w-3xl space-y-5">
    <div>
        <h1 class="text-2xl font-semibold text-slate-900">My deliveries</h1>
        <p class="mt-1 text-sm text-slate-500">What you are taking to customers. Record each step as it happens; when your phone allows it, the place you are at is recorded with it.</p>
    </div>

    <x-status />
    @error('workflow')<div class="rounded-lg border border-rose-200 bg-rose-50 px-3 py-2 text-sm text-rose-700" role="alert">{{ $message }}</div>@enderror

    @forelse ($open as $s)
        <section class="card" wire:key="md-{{ $s->id }}" aria-labelledby="md-h-{{ $s->id }}">
            <div class="card-header flex-wrap gap-2">
                <h2 id="md-h-{{ $s->id }}" class="text-sm font-semibold text-slate-900">{{ $s->customer_name }} <a href="{{ route('delivery.shipments.show', $s) }}" wire:navigate class="font-mono text-xs font-normal text-brand-700 hover:underline">{{ $s->shipment_number }}</a></h2>
                <span class="flex items-center gap-2">
                    <x-delivery-status :status="$s->status" />
                    @if ($s->isLate($today))<span class="badge bg-rose-100 text-rose-800">Late</span>@endif
                </span>
            </div>
            <div class="card-body space-y-3 text-sm">
                <div class="text-slate-700">
                    @foreach ($s->addressLines() as $line)<p>{{ $line }}</p>@endforeach
                    <p class="mt-1 text-xs text-slate-500">{{ $s->packages }} {{ $s->packages === 1 ? 'package' : 'packages' }} · promised by {{ $s->promised_by->format('d-m-Y') }}</p>
                </div>
                <div class="flex flex-wrap gap-2">
                    @if ($s->contact_phone)<a href="tel:{{ $s->contact_phone }}" class="btn-secondary btn-sm">Call {{ $s->contact_name ?: 'the customer' }}</a>@endif
                    <a href="https://www.google.com/maps/search/?api=1&query={{ rawurlencode(implode(', ', $s->addressLines())) }}" target="_blank" rel="noopener noreferrer" class="btn-secondary btn-sm">Directions</a>
                </div>
                @if ($acting === $s->id)
                    <form class="space-y-3 rounded-lg border border-slate-200 bg-slate-50 p-3" novalidate
                          x-data="{ locating: false, note: '' }"
                          x-on:submit.prevent="
                              const send = () => { locating = false; $wire.saveStep(); };
                              if (! navigator.geolocation || ! window.isSecureContext) { note = 'This phone cannot give its position here: the step is recorded without it.'; send(); return; }
                              locating = true;
                              navigator.geolocation.getCurrentPosition(
                                  (p) => { $wire.latitude = String(p.coords.latitude); $wire.longitude = String(p.coords.longitude); $wire.accuracy = String(Math.round(p.coords.accuracy)); send(); },
                                  () => { note = 'No position (not allowed or not found): the step is recorded without it.'; send(); },
                                  { enableHighAccuracy: true, timeout: 10000, maximumAge: 60000 });">
                        <p class="font-medium text-slate-900">{{ Shipment::STATUSES[$action] ?? $action }}</p>
                        @if ($action === 'delivered')
                            <div>
                                <label for="md-rcv" class="label">Received by</label>
                                <input id="md-rcv" type="text" wire:model="receivedBy" class="input" maxlength="150" autocomplete="off">
                                @error('received_by')<p class="error">{{ $message }}</p>@enderror
                            </div>
                        @endif
                        <div>
                            <label for="md-rem" class="label">{{ $action === 'failed_attempt' ? 'Why could it not be delivered?' : 'Note' }}</label>
                            <input id="md-rem" type="text" wire:model="remarks" class="input" maxlength="300" autocomplete="off">
                            @error('remarks')<p class="error">{{ $message }}</p>@enderror
                        </div>
                        @error('status')<p class="error">{{ $message }}</p>@enderror
                        @error('latitude')<p class="error">{{ $message }}</p>@enderror
                        <p class="text-xs text-slate-500" x-show="note" x-text="note"></p>
                        <div class="flex justify-end gap-2">
                            <button type="button" wire:click="dismiss" class="btn-secondary btn-sm">Back</button>
                            <button type="submit" class="btn-primary btn-sm" x-bind:disabled="locating" data-testid="md-save"><span x-show="! locating">Record it</span><span x-show="locating" x-cloak>Finding where you are…</span></button>
                        </div>
                    </form>
                @else
                    <div class="flex flex-wrap gap-2" data-testid="md-actions-{{ $s->id }}">
                        @if ($s->status === 'booked')<button type="button" wire:click="startStep({{ $s->id }}, 'dispatched')" class="btn-secondary">Picked up</button>@endif
                        @if (in_array($s->status, ['booked', 'dispatched', 'in_transit', 'failed_attempt'], true))<button type="button" wire:click="startStep({{ $s->id }}, 'out_for_delivery')" class="btn-secondary">On the way to the customer</button>@endif
                        <button type="button" wire:click="startStep({{ $s->id }}, 'delivered')" class="btn-primary">Delivered</button>
                        <button type="button" wire:click="startStep({{ $s->id }}, 'failed_attempt')" class="btn-ghost text-amber-700">Could not deliver</button>
                    </div>
                @endif
            </div>
        </section>
    @empty
        <div class="card"><p class="card-body text-sm text-slate-500">Nothing to deliver right now.</p></div>
    @endforelse

    @if ($done->isNotEmpty())
        <section class="card" aria-labelledby="md-done">
            <div class="card-header"><h2 id="md-done" class="text-sm font-semibold text-slate-900">Finished in the last two days</h2></div>
            <ul class="divide-y divide-slate-100 text-sm">
                @foreach ($done as $s)
                    <li class="flex flex-wrap justify-between gap-2 px-5 py-2.5" wire:key="mdd-{{ $s->id }}"><span>{{ $s->customer_name }} <a href="{{ route('delivery.shipments.show', $s) }}" wire:navigate class="font-mono text-xs text-brand-700 hover:underline" data-testid="md-done-link">{{ $s->shipment_number }}</a></span><span class="flex items-center gap-2"><x-delivery-status :status="$s->status" /><span class="tabular-nums text-xs text-slate-500">{{ $s->status_at->format('d-m H:i') }}</span></span></li>
                @endforeach
            </ul>
        </section>
    @endif
</div>

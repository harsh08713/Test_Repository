@php use App\Modules\Delivery\Models\Carrier; use App\Modules\Shared\Support\Format; @endphp
<div class="mx-auto max-w-4xl space-y-5">
    <div>
        <p class="text-sm text-slate-500"><a href="{{ route('delivery.shipments.index') }}" wire:navigate class="hover:text-brand-700">Deliveries</a></p>
        <h1 class="mt-1 text-2xl font-semibold text-slate-900">{{ $editing ? 'Correct the shipment' : 'Send the goods of an invoice' }}</h1>
        <p class="mt-1 text-sm text-slate-500">Book who takes the goods and where they go. Once they leave, only their progress is recorded.</p>
    </div>

    @error('invoice')<div class="rounded-lg border border-rose-200 bg-rose-50 px-3 py-2 text-sm text-rose-700" role="alert">{{ $message }}</div>@enderror

    @if ($invoice === null)
        <section class="card" aria-labelledby="s-inv">
            <div class="card-header"><h2 id="s-inv" class="text-sm font-semibold text-slate-900">Which invoice?</h2></div>
            <div class="card-body">
                <label for="sh-inv" class="label">Find an issued invoice</label>
                <input id="sh-inv" type="search" wire:model.live.debounce.300ms="invoiceSearch" class="input max-w-md" autocomplete="off" placeholder="Invoice number or customer…">
                @if ($invoiceResults->isNotEmpty())
                    <ul class="mt-1 max-w-md divide-y divide-slate-100 rounded-lg border border-slate-200 text-sm">
                        @foreach ($invoiceResults as $hit)
                            <li><button type="button" wire:click="chooseInvoice({{ $hit->id }})" class="block min-h-7 w-full px-3 py-1.5 text-left hover:bg-slate-50"><span class="font-mono text-xs">{{ $hit->invoice_number }}</span> · {{ $hit->party_name }} · ₹ {{ Format::number($hit->grand_total, 2) }}</button></li>
                        @endforeach
                    </ul>
                @endif
            </div>
        </section>
    @else
        <form wire:submit="save" class="space-y-5" novalidate>
            <section class="card" aria-labelledby="s-what">
                <div class="card-header flex-wrap gap-2">
                    <h2 id="s-what" class="text-sm font-semibold text-slate-900">Invoice <span class="font-mono">{{ $invoice->invoice_number }}</span> · {{ $invoice->party_name }}</h2>
                    @unless ($editing)<button type="button" wire:click="changeInvoice" class="btn-ghost btn-sm">Another invoice</button>@endunless
                </div>
                <div class="card-body text-sm text-slate-600">
                    Dated {{ $invoice->invoice_date->format('d-m-Y') }} · ₹ {{ Format::number($invoice->grand_total, 2) }} · from {{ $invoice->location?->name }}
                    @if ($earlier->isNotEmpty())
                        <span class="mt-1 block text-amber-800">Already sent on: @foreach ($earlier as $e){{ $e->shipment_number }} ({{ \App\Modules\Delivery\Models\Shipment::STATUSES[$e->status] ?? $e->status }}){{ $loop->last ? '' : ', ' }}@endforeach</span>
                    @endif
                </div>
            </section>

            <section class="card" aria-labelledby="s-how">
                <div class="card-header"><h2 id="s-how" class="text-sm font-semibold text-slate-900">Who takes it</h2></div>
                <div class="card-body grid gap-4 sm:grid-cols-3">
                    <div class="sm:col-span-1">
                        <label for="sh-carrier" class="label">Carrier</label>
                        <select id="sh-carrier" wire:model.live="form.carrier_id" class="input">
                            <option value="">Choose…</option>
                            @foreach ($carriers as $c)<option value="{{ $c->id }}">{{ $c->name }} · {{ Carrier::KINDS[$c->kind] ?? $c->kind }}</option>@endforeach
                        </select>
                        @error('form.carrier_id')<p class="error">{{ $message }}</p>@enderror
                    </div>
                    @if ($chosenCarrier?->isTracked())
                        <div>
                            <label for="sh-awb" class="label">Tracking number <span class="font-normal text-slate-500">(AWB / docket / LR)</span></label>
                            <input id="sh-awb" type="text" wire:model="form.tracking_number" class="input font-mono" maxlength="60" autocomplete="off">
                            <p class="mt-1 text-xs text-slate-500">Needed before the goods leave.</p>
                            @error('form.tracking_number')<p class="error">{{ $message }}</p>@enderror
                        </div>
                    @endif
                    @if (in_array($chosenCarrier?->kind, ['own_fleet', 'transporter'], true))
                        <div>
                            <label for="sh-veh" class="label">Vehicle number</label>
                            <input id="sh-veh" type="text" wire:model="form.vehicle_number" class="input uppercase" maxlength="15" autocomplete="off" placeholder="GJ01AB1234">
                            @error('form.vehicle_number')<p class="error">{{ $message }}</p>@enderror
                        </div>
                    @endif
                    @if ($chosenCarrier?->kind === 'own_fleet')
                        <div>
                            <label for="sh-driver" class="label">Our delivery person</label>
                            <select id="sh-driver" wire:model="form.driver_user_id" class="input">
                                <option value="">— (type the driver below)</option>
                                @foreach ($drivers as $d)<option value="{{ $d->id }}">{{ $d->name }}</option>@endforeach
                            </select>
                            <p class="mt-1 text-xs text-slate-500">They see it under My deliveries and record the delivery on their phone.</p>
                            @error('form.driver_user_id')<p class="error">{{ $message }}</p>@enderror
                        </div>
                    @endif
                    @if (in_array($chosenCarrier?->kind, ['own_fleet', 'transporter'], true))
                        <div>
                            <label for="sh-dname" class="label">Driver’s name</label>
                            <input id="sh-dname" type="text" wire:model="form.driver_name" class="input" maxlength="100" autocomplete="off">
                            @error('form.driver_name')<p class="error">{{ $message }}</p>@enderror
                        </div>
                        <div>
                            <label for="sh-dphone" class="label">Driver’s phone</label>
                            <input id="sh-dphone" type="tel" wire:model="form.driver_phone" class="input" maxlength="15" autocomplete="off">
                            @error('form.driver_phone')<p class="error">{{ $message }}</p>@enderror
                        </div>
                    @endif
                    <div>
                        <label for="sh-promise" class="label">Delivery promised by</label>
                        <input id="sh-promise" type="date" wire:model="form.promised_by" class="input">
                        @error('form.promised_by')<p class="error">{{ $message }}</p>@enderror
                    </div>
                    <div>
                        <label for="sh-pk" class="label">Packages</label>
                        <input id="sh-pk" type="text" inputmode="numeric" wire:model="form.packages" class="input tabular-nums" autocomplete="off">
                        @error('form.packages')<p class="error">{{ $message }}</p>@enderror
                    </div>
                    <div>
                        <label for="sh-wt" class="label">Weight (kg)</label>
                        <input id="sh-wt" type="text" inputmode="decimal" wire:model="form.weight_kg" class="input tabular-nums" autocomplete="off">
                        @error('form.weight_kg')<p class="error">{{ $message }}</p>@enderror
                    </div>
                    <div>
                        <label for="sh-val" class="label">Value of the goods (₹)</label>
                        <input id="sh-val" type="text" inputmode="decimal" wire:model="form.declared_value" class="input tabular-nums" autocomplete="off">
                        @error('form.declared_value')<p class="error">{{ $message }}</p>@enderror
                    </div>
                    <div>
                        <label for="sh-fr" class="label">Freight (₹) <span class="font-normal text-slate-500">(optional)</span></label>
                        <input id="sh-fr" type="text" inputmode="decimal" wire:model="form.freight_amount" class="input tabular-nums" autocomplete="off">
                        @error('form.freight_amount')<p class="error">{{ $message }}</p>@enderror
                    </div>
                </div>
            </section>

            <section class="card" aria-labelledby="s-where">
                <div class="card-header"><h2 id="s-where" class="text-sm font-semibold text-slate-900">Where it goes</h2></div>
                <div class="card-body grid gap-4 sm:grid-cols-2">
                    <div>
                        <label for="sh-cn" class="label">Contact at the customer</label>
                        <input id="sh-cn" type="text" wire:model="form.contact_name" class="input" maxlength="150" autocomplete="off">
                        @error('form.contact_name')<p class="error">{{ $message }}</p>@enderror
                    </div>
                    <div>
                        <label for="sh-cp" class="label">Contact’s phone</label>
                        <input id="sh-cp" type="tel" wire:model="form.contact_phone" class="input" maxlength="15" autocomplete="off">
                        @error('form.contact_phone')<p class="error">{{ $message }}</p>@enderror
                    </div>
                    <div class="sm:col-span-2">
                        <label for="sh-a1" class="label">Address</label>
                        <input id="sh-a1" type="text" wire:model="form.address_line1" class="input" maxlength="200" autocomplete="off">
                        @error('form.address_line1')<p class="error">{{ $message }}</p>@enderror
                        <label for="sh-a2" class="sr-only">Address, second line</label>
                        <input id="sh-a2" type="text" wire:model="form.address_line2" class="input mt-2" maxlength="200" autocomplete="off">
                        @error('form.address_line2')<p class="error">{{ $message }}</p>@enderror
                    </div>
                    <div>
                        <label for="sh-city" class="label">City / town</label>
                        <input id="sh-city" type="text" wire:model="form.city" class="input" maxlength="100" autocomplete="off">
                        @error('form.city')<p class="error">{{ $message }}</p>@enderror
                    </div>
                    <div class="grid grid-cols-2 gap-4">
                        <div>
                            <label for="sh-pin" class="label">PIN code</label>
                            <input id="sh-pin" type="text" inputmode="numeric" wire:model="form.pin_code" class="input tabular-nums" maxlength="6" autocomplete="off">
                            @error('form.pin_code')<p class="error">{{ $message }}</p>@enderror
                        </div>
                        <div>
                            <label for="sh-state" class="label">State</label>
                            <input id="sh-state" type="text" wire:model="form.state_name" class="input" maxlength="100" autocomplete="off">
                            @error('form.state_name')<p class="error">{{ $message }}</p>@enderror
                        </div>
                    </div>
                    <div class="sm:col-span-2">
                        <label for="sh-rem" class="label">Notes <span class="font-normal text-slate-500">(internal)</span></label>
                        <textarea id="sh-rem" rows="2" wire:model="form.remarks" class="input" maxlength="1000"></textarea>
                        @error('form.remarks')<p class="error">{{ $message }}</p>@enderror
                    </div>
                </div>
            </section>

            <div class="flex justify-end gap-3">
                <a href="{{ route('delivery.shipments.index') }}" wire:navigate class="btn-secondary">Cancel</a>
                <button type="submit" class="btn-primary" wire:loading.attr="disabled">{{ $editing ? 'Save' : 'Book the shipment' }}</button>
            </div>
        </form>
    @endif
</div>

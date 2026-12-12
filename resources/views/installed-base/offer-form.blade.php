@php use App\Modules\Shared\Support\Format; @endphp
<div class="mx-auto max-w-5xl space-y-5">
    <div>
        <p class="text-sm text-slate-500"><a href="{{ route('installed-base.offers.index') }}" wire:navigate class="hover:text-brand-700">Upgrade offers</a></p>
        <h1 class="mt-1 text-2xl font-semibold text-slate-900">{{ $editing ? 'Change the offer' : 'New upgrade offer' }}</h1>
        <p class="mt-1 text-sm text-slate-500">New machines at the list rate, against a buyback of the customer’s old ones. Someone else approves it before it is sent.</p>
    </div>

    @error('form')<div class="rounded-lg border border-rose-200 bg-rose-50 px-3 py-2 text-sm text-rose-700" role="alert">{{ $message }}</div>@enderror

    <form wire:submit="save" class="space-y-5" novalidate>
        <section class="card" aria-labelledby="s-cust">
            <div class="card-header"><h2 id="s-cust" class="text-sm font-semibold text-slate-900">Customer and dates</h2></div>
            <div class="card-body grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                <div class="sm:col-span-2">
                    @if ($customerId !== '')
                        <span class="label">Customer</span>
                        <div class="flex items-center justify-between gap-2 rounded-lg border border-slate-200 bg-slate-50 px-3 py-2 text-sm">
                            <span class="truncate text-slate-900">{{ $customerLabel }}</span>
                            <button type="button" wire:click="clearCustomer" class="min-h-7 shrink-0 text-xs text-brand-700 hover:underline">Change</button>
                        </div>
                    @else
                        <label for="of-cust" class="label">Customer</label>
                        <input id="of-cust" type="search" wire:model.live.debounce.300ms="customerSearch" class="input" autocomplete="off" placeholder="Search approved customers…">
                        @if ($customers !== [])
                            <ul class="mt-1 divide-y divide-slate-100 rounded-lg border border-slate-200 text-sm">
                                @foreach ($customers as $c)<li><button type="button" wire:click="pickCustomer({{ $c['id'] }})" class="block min-h-7 w-full px-3 py-1.5 text-left hover:bg-slate-50">{{ $c['name'] }}</button></li>@endforeach
                            </ul>
                        @endif
                    @endif
                    @error('customer_ledger_id')<p class="error">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label for="of-loc" class="label">Branch</label>
                    <select id="of-loc" wire:model.live="locationId" class="input">
                        <option value="">Select…</option>
                        @foreach ($branches as $id => $name)<option value="{{ $id }}">{{ $name }}</option>@endforeach
                    </select>
                    @error('location_id')<p class="error">{{ $message }}</p>@enderror
                </div>
                <div><label for="of-date" class="label">Offer date</label><input id="of-date" type="date" wire:model.live="offerDate" class="input">@error('offer_date')<p class="error">{{ $message }}</p>@enderror</div>
                <div><label for="of-valid" class="label">Valid until</label><input id="of-valid" type="date" wire:model.live="validUntil" class="input">@error('valid_until')<p class="error">{{ $message }}</p>@enderror</div>
                <div>
                    <label for="of-pos" class="label">Place of supply</label>
                    <select id="of-pos" wire:model.live="placeOfSupply" class="input">
                        <option value="">The customer’s state</option>
                        @foreach ($states as $code => $name)<option value="{{ $code }}">{{ $name }} ({{ $code }})</option>@endforeach
                    </select>
                    @error('place_of_supply')<p class="error">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label for="of-owner" class="label">Handled by</label>
                    <select id="of-owner" wire:model="ownerId" class="input">
                        <option value="">—</option>
                        @foreach ($owners as $id => $name)<option value="{{ $id }}">{{ $name }}</option>@endforeach
                    </select>
                    @error('owner_id')<p class="error">{{ $message }}</p>@enderror
                </div>
            </div>
        </section>

        <section class="card" aria-labelledby="s-new">
            <div class="card-header flex-wrap gap-2">
                <h2 id="s-new" class="text-sm font-semibold text-slate-900">New machines</h2>
                @if (count($rows) < $max) <button type="button" wire:click="addRow" class="btn-secondary btn-sm">Add a machine</button> @endif
            </div>
            <div class="card-body space-y-3">
                @error('items')<p class="error">{{ $message }}</p>@enderror
                @foreach ($rows as $i => $row)
                    <div class="grid gap-3 rounded-lg border border-slate-200 p-3 sm:grid-cols-12" wire:key="on-{{ $row['key'] }}">
                        <div class="sm:col-span-5">
                            @if (($row['item_id'] ?? '') !== '')
                                <span class="label">Item</span>
                                <div class="flex items-center justify-between gap-2 rounded-lg border border-slate-200 bg-slate-50 px-3 py-2 text-sm">
                                    <span class="truncate text-slate-900">{{ $row['item_label'] }}</span>
                                    <button type="button" wire:click="clearItem({{ $i }})" class="min-h-7 shrink-0 text-xs text-brand-700 hover:underline">Change</button>
                                </div>
                            @else
                                <label for="on{{ $i }}-s" class="label">Find an item</label>
                                <input id="on{{ $i }}-s" type="search" wire:model.live.debounce.300ms="rows.{{ $i }}.search" class="input" autocomplete="off" placeholder="Code or name…">
                                @if (! empty($results[$i]))
                                    <ul class="mt-1 divide-y divide-slate-100 rounded-lg border border-slate-200 text-sm">
                                        @foreach ($results[$i] as $hit)<li><button type="button" wire:click="pickItem({{ $i }}, {{ $hit['id'] }})" class="block min-h-7 w-full px-3 py-1.5 text-left hover:bg-slate-50">{{ $hit['label'] }}</button></li>@endforeach
                                    </ul>
                                @endif
                            @endif
                            @error("items.$i.item_id")<p class="error">{{ $message }}</p>@enderror
                            @if (isset($listRates[$i]) && is_numeric($listRates[$i]))<p class="mt-1 text-xs text-slate-500">List rate ₹ {{ Format::number($listRates[$i], 2) }}</p>@endif
                        </div>
                        <div class="sm:col-span-2">
                            <label for="on{{ $i }}-q" class="label">Quantity</label>
                            <input id="on{{ $i }}-q" type="text" inputmode="decimal" wire:model.live.debounce.600ms="rows.{{ $i }}.quantity" class="input tabular-nums" autocomplete="off">
                            @error("items.$i.quantity")<p class="error">{{ $message }}</p>@enderror
                        </div>
                        <div class="sm:col-span-2">
                            <label for="on{{ $i }}-u" class="label">Unit</label>
                            <select id="on{{ $i }}-u" wire:model.live="rows.{{ $i }}.unit_id" class="input">
                                <option value="">—</option>
                                @foreach ($itemUnits[$i] ?? [] as $id => $name)<option value="{{ $id }}">{{ $name }}</option>@endforeach
                            </select>
                            @error("items.$i.unit_id")<p class="error">{{ $message }}</p>@enderror
                        </div>
                        <div class="sm:col-span-2">
                            <label for="on{{ $i }}-r" class="label">Special rate (₹)</label>
                            <input id="on{{ $i }}-r" type="text" inputmode="decimal" wire:model.live.debounce.600ms="rows.{{ $i }}.rate" class="input tabular-nums" autocomplete="off" placeholder="list rate">
                            @error("items.$i.rate")<p class="error">{{ $message }}</p>@enderror
                        </div>
                        <div class="flex items-end sm:col-span-1">
                            @if (count($rows) > 1) <button type="button" wire:click="removeRow({{ $i }})" class="btn-ghost btn-sm text-rose-600">Remove</button> @endif
                        </div>
                        @if (trim($row['rate'] ?? '') !== '')
                            <div class="sm:col-span-12">
                                <label for="on{{ $i }}-why" class="label">Why a special rate?</label>
                                <input id="on{{ $i }}-why" type="text" wire:model="rows.{{ $i }}.rate_reason" class="input" maxlength="500" autocomplete="off">
                                @error("items.$i.rate_reason")<p class="error">{{ $message }}</p>@enderror
                            </div>
                        @endif
                    </div>
                @endforeach
            </div>
        </section>

        <section class="card" aria-labelledby="s-bb">
            <div class="card-header flex-wrap gap-2">
                <h2 id="s-bb" class="text-sm font-semibold text-slate-900">Buyback of old machines</h2>
                @if ($machines !== []) <button type="button" wire:click="addBuyback" class="btn-secondary btn-sm">Take back a machine</button> @endif
            </div>
            <div class="card-body space-y-3">
                @error('buybacks')<p class="error">{{ $message }}</p>@enderror
                @if ($customerId === '')
                    <p class="text-sm text-slate-500">Choose the customer first: their machines in service are offered here.</p>
                @elseif ($machines === [])
                    <p class="text-sm text-slate-500">No machine of this customer is recorded in the installed base. <a href="{{ route('installed-base.machines.create', ['customer' => $customerId]) }}" wire:navigate class="text-brand-700 hover:underline">Record one</a> to offer a buyback.</p>
                @elseif ($buybacks === [])
                    <p class="text-sm text-slate-500">No buyback on this offer.</p>
                @endif
                @foreach ($buybacks as $i => $b)
                    <div class="grid gap-3 rounded-lg border border-slate-200 p-3 sm:grid-cols-12" wire:key="bb-{{ $b['key'] }}">
                        <div class="sm:col-span-6">
                            <label for="bb{{ $i }}-m" class="label">Machine</label>
                            <select id="bb{{ $i }}-m" wire:model.live="buybacks.{{ $i }}.installed_machine_id" class="input">
                                <option value="">Select…</option>
                                @foreach ($machines as $id => $label)<option value="{{ $id }}">{{ $label }}</option>@endforeach
                            </select>
                            @error("buybacks.$i.installed_machine_id")<p class="error">{{ $message }}</p>@enderror
                        </div>
                        <div class="sm:col-span-3">
                            <label for="bb{{ $i }}-c" class="label">Condition</label>
                            <select id="bb{{ $i }}-c" wire:model.live="buybacks.{{ $i }}.condition" class="input">
                                @foreach ($conditions as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach
                            </select>
                            @error("buybacks.$i.condition")<p class="error">{{ $message }}</p>@enderror
                        </div>
                        <div class="sm:col-span-2">
                            <label for="bb{{ $i }}-v" class="label">Buyback (₹)</label>
                            <input id="bb{{ $i }}-v" type="text" inputmode="decimal" wire:model.live.debounce.600ms="buybacks.{{ $i }}.buyback_value" class="input tabular-nums" autocomplete="off"
                                   placeholder="{{ isset($suggested[$i]['value']) && $suggested[$i]['value'] !== null ? number_format((float) $suggested[$i]['value'], 0, '.', '') : 'value' }}">
                            @error("buybacks.$i.buyback_value")<p class="error">{{ $message }}</p>@enderror
                        </div>
                        <div class="flex items-end sm:col-span-1"><button type="button" wire:click="removeBuyback({{ $i }})" class="btn-ghost btn-sm text-rose-600">Remove</button></div>
                        <div class="sm:col-span-12 text-xs text-slate-500" data-testid="bb-suggest-{{ $i }}">
                            @if (isset($suggested[$i]))
                                @if ($suggested[$i]['value'] === null)
                                    No suggestion (no price paid, no list rate): type a value and say why.
                                @else
                                    Suggested ₹ {{ Format::number($suggested[$i]['value'], 0) }} — {{ $suggested[$i]['residual_percent'] }} % of {{ $suggested[$i]['base_source'] === 'paid' ? 'the price paid' : 'the list rate' }} (₹ {{ Format::number($suggested[$i]['base'], 0) }}) for its age, × {{ $suggested[$i]['condition_percent'] }} % for its condition. Leave the value blank to offer it.
                                @endif
                            @endif
                        </div>
                        @if (trim($b['buyback_value'] ?? '') !== '' || (isset($suggested[$i]) && $suggested[$i]['value'] === null))
                            <div class="sm:col-span-12">
                                <label for="bb{{ $i }}-why" class="label">Why this value? <span class="font-normal text-slate-500">(needed above the suggestion)</span></label>
                                <input id="bb{{ $i }}-why" type="text" wire:model="buybacks.{{ $i }}.value_reason" class="input" maxlength="500" autocomplete="off">
                                @error("buybacks.$i.value_reason")<p class="error">{{ $message }}</p>@enderror
                            </div>
                        @endif
                    </div>
                @endforeach
            </div>
        </section>

        <section class="card" aria-labelledby="s-total">
            <div class="card-header"><h2 id="s-total" class="text-sm font-semibold text-slate-900">What the customer pays</h2></div>
            <div class="card-body space-y-1 text-sm" aria-live="polite" data-testid="offer-totals">
                @if ($preview['problems'] !== [])
                    <p class="text-xs text-slate-500">Figures appear once these are sorted: {{ implode(' ', array_slice($preview['problems'], 0, 3)) }}</p>
                @endif
                <div class="flex flex-wrap justify-between gap-2"><span class="text-slate-600">New machines before GST</span><span class="tabular-nums">₹ {{ Format::number($preview['totals']['taxable'], 2) }}</span></div>
                <div class="flex flex-wrap justify-between gap-2"><span class="text-slate-600">GST ({{ $preview['supply_type'] === 'inter' ? 'IGST' : ($preview['supply_type'] === 'intra' ? 'CGST + SGST' : '—') }})</span><span class="tabular-nums">₹ {{ Format::number($preview['totals']['tax'], 2) }}</span></div>
                <div class="flex flex-wrap justify-between gap-2 font-medium"><span>New machines with GST</span><span class="tabular-nums">₹ {{ Format::number($preview['totals']['grand_total'], 2) }}</span></div>
                <div class="flex flex-wrap justify-between gap-2 text-emerald-700"><span>Less: buyback of old machines</span><span class="tabular-nums">− ₹ {{ Format::number($preview['totals']['buyback'], 2) }}</span></div>
                <div class="flex flex-wrap justify-between gap-2 border-t border-slate-200 pt-1 text-base font-semibold text-slate-900"><span>Net payable</span><span class="tabular-nums">₹ {{ Format::number($preview['totals']['net'], 2) }}</span></div>
                <p class="text-xs text-slate-500">The new machines are invoiced at their full price with GST; the buyback is adjusted against the payment.</p>
            </div>
        </section>

        <section class="card" aria-labelledby="s-terms">
            <div class="card-header"><h2 id="s-terms" class="text-sm font-semibold text-slate-900">Terms</h2></div>
            <div class="card-body space-y-3">
                <div><label for="of-terms" class="label">Printed on the offer</label><textarea id="of-terms" rows="5" wire:model="terms" class="input" maxlength="3000"></textarea>@error('terms')<p class="error">{{ $message }}</p>@enderror</div>
                <div><label for="of-rem" class="label">Internal remarks</label><textarea id="of-rem" rows="2" wire:model="remarks" class="input" maxlength="1000"></textarea>@error('remarks')<p class="error">{{ $message }}</p>@enderror</div>
            </div>
        </section>

        <div class="flex justify-end gap-3">
            <a href="{{ route('installed-base.offers.index') }}" wire:navigate class="btn-secondary">Cancel</a>
            <button type="submit" class="btn-primary" wire:loading.attr="disabled">Save as draft</button>
        </div>
    </form>
</div>

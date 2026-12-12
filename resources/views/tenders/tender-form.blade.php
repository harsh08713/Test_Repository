@php use App\Modules\Shared\Support\Format; use App\Modules\Tenders\Models\Tender; @endphp
<div class="mx-auto max-w-5xl space-y-5">
    <div>
        <p class="text-sm text-slate-500"><a href="{{ route('tenders.index') }}" wire:navigate class="hover:text-brand-700">Tenders</a></p>
        <h1 class="mt-1 text-2xl font-semibold text-slate-900">{{ $editing ? 'Change the bid' : 'New tender' }}</h1>
        <p class="mt-1 text-sm text-slate-500">Enter the tender as published. Price the items, then someone else approves the bid before it is submitted.</p>
    </div>

    @error('form')<div class="rounded-lg border border-rose-200 bg-rose-50 px-3 py-2 text-sm text-rose-700" role="alert">{{ $message }}</div>@enderror

    <form wire:submit="save" class="space-y-5" novalidate>
        <section class="card" aria-labelledby="s-tender">
            <div class="card-header"><h2 id="s-tender" class="text-sm font-semibold text-slate-900">The tender</h2></div>
            <div class="card-body grid gap-4 sm:grid-cols-2">
                <div class="sm:col-span-2">
                    <label for="tn-title" class="label">What it is for</label>
                    <input id="tn-title" type="text" wire:model="title" class="input" maxlength="300" placeholder="e.g. Supply and installation of 10 multipara patient monitors for the ICU">
                    @error('title')<p class="error">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label for="tn-portal" class="label">Published on</label>
                    <select id="tn-portal" wire:model="portal" class="input">
                        @foreach (Tender::PORTALS as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach
                    </select>
                    @error('portal')<p class="error">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label for="tn-ref" class="label">Tender / bid number on the portal</label>
                    <input id="tn-ref" type="text" wire:model="referenceNo" class="input" maxlength="100" autocomplete="off" placeholder="e.g. GEM/2026/B/1234567">
                    @error('reference_no')<p class="error">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label for="tn-loc" class="label">Branch bidding</label>
                    <select id="tn-loc" wire:model.live="locationId" class="input">
                        <option value="">Select…</option>
                        @foreach ($branches as $id => $name)<option value="{{ $id }}">{{ $name }}</option>@endforeach
                    </select>
                    @error('location_id')<p class="error">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label for="tn-owner" class="label">Handled by</label>
                    <select id="tn-owner" wire:model="ownerId" class="input">
                        <option value="">—</option>
                        @foreach ($owners as $id => $name)<option value="{{ $id }}">{{ $name }}</option>@endforeach
                    </select>
                    @error('owner_id')<p class="error">{{ $message }}</p>@enderror
                </div>
                <div class="sm:col-span-2">
                    <label for="tn-scope" class="label">Scope and special conditions <span class="font-normal text-slate-500">(optional)</span></label>
                    <textarea id="tn-scope" rows="3" wire:model="scope" class="input" maxlength="5000" placeholder="Warranty and CMC years asked for, installation and training, delivery period, buyback of old equipment…"></textarea>
                    @error('scope')<p class="error">{{ $message }}</p>@enderror
                </div>
            </div>
        </section>

        <section class="card" aria-labelledby="s-buyer">
            <div class="card-header"><h2 id="s-buyer" class="text-sm font-semibold text-slate-900">The buyer</h2></div>
            <div class="card-body grid gap-4 sm:grid-cols-2">
                <div>
                    <label for="tn-btype" class="label">Kind of buyer</label>
                    <select id="tn-btype" wire:model="buyerType" class="input">
                        @foreach (Tender::BUYER_TYPES as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach
                    </select>
                    @error('buyer_type')<p class="error">{{ $message }}</p>@enderror
                </div>
                <div>
                    @if ($buyerLedgerId !== '')
                        <span class="label">Customer in our books</span>
                        <div class="flex items-center justify-between gap-2 rounded-lg border border-slate-200 bg-slate-50 px-3 py-2 text-sm">
                            <span class="truncate text-slate-900">{{ $buyerLabel }}</span>
                            <button type="button" wire:click="clearBuyer" class="min-h-7 shrink-0 text-xs text-brand-700 hover:underline">Change</button>
                        </div>
                    @else
                        <label for="tn-bsearch" class="label">Customer in our books <span class="font-normal text-slate-500">(optional)</span></label>
                        <input id="tn-bsearch" type="search" wire:model.live.debounce.300ms="buyerSearch" class="input" autocomplete="off" placeholder="Search approved customers…">
                        @if ($buyers !== [])
                            <ul class="mt-1 divide-y divide-slate-100 rounded-lg border border-slate-200 text-sm">
                                @foreach ($buyers as $b)
                                    <li><button type="button" wire:click="pickBuyer({{ $b['id'] }})" class="block min-h-7 w-full px-3 py-1.5 text-left hover:bg-slate-50">{{ $b['name'] }}</button></li>
                                @endforeach
                            </ul>
                        @endif
                    @endif
                    @error('buyer_ledger_id')<p class="error">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label for="tn-bname" class="label">Tendering authority</label>
                    <input id="tn-bname" type="text" wire:model="buyerName" class="input" maxlength="200" placeholder="e.g. Medical Superintendent, Civil Hospital">
                    @error('buyer_name')<p class="error">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label for="tn-dept" class="label">Department <span class="font-normal text-slate-500">(optional)</span></label>
                    <input id="tn-dept" type="text" wire:model="department" class="input" maxlength="150" placeholder="e.g. Anaesthesiology">
                    @error('department')<p class="error">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label for="tn-city" class="label">City</label>
                    <input id="tn-city" type="text" wire:model="buyerCity" class="input" maxlength="100">
                    @error('buyer_city')<p class="error">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label for="tn-pos" class="label">State the goods go to (place of supply)</label>
                    <select id="tn-pos" wire:model.live="placeOfSupply" class="input">
                        <option value="">Select…</option>
                        @foreach ($states as $code => $name)<option value="{{ $code }}">{{ $name }} ({{ $code }})</option>@endforeach
                    </select>
                    @error('place_of_supply')<p class="error">{{ $message }}</p>@enderror
                </div>
            </div>
        </section>

        <section class="card" aria-labelledby="s-dates">
            <div class="card-header"><h2 id="s-dates" class="text-sm font-semibold text-slate-900">Dates and money asked for</h2></div>
            <div class="card-body grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                <div>
                    <label for="tn-pub" class="label">Published on</label>
                    <input id="tn-pub" type="date" wire:model="publishedOn" class="input">
                    @error('published_on')<p class="error">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label for="tn-prebid" class="label">Pre-bid meeting</label>
                    <input id="tn-prebid" type="datetime-local" wire:model="prebidAt" class="input">
                    @error('prebid_at')<p class="error">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label for="tn-due" class="label">Bids close</label>
                    <input id="tn-due" type="datetime-local" wire:model="dueAt" class="input">
                    @error('due_at')<p class="error">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label for="tn-opens" class="label">Technical bids open</label>
                    <input id="tn-opens" type="datetime-local" wire:model="opensAt" class="input">
                    @error('opens_at')<p class="error">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label for="tn-est" class="label">Buyer’s estimate (₹)</label>
                    <input id="tn-est" type="text" inputmode="decimal" wire:model="estimatedValue" class="input tabular-nums" autocomplete="off">
                    @error('estimated_value')<p class="error">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label for="tn-emd" class="label">EMD (₹)</label>
                    <input id="tn-emd" type="text" inputmode="decimal" wire:model.live.debounce.600ms="emdAmount" class="input tabular-nums" autocomplete="off">
                    @error('emd_amount')<p class="error">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label for="tn-emdmode" class="label">EMD given as</label>
                    <select id="tn-emdmode" wire:model="emdMode" class="input" @disabled(trim($emdAmount) === '' || (float) $emdAmount <= 0)>
                        <option value="">—</option>
                        @foreach (Tender::EMD_MODES as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach
                    </select>
                    @error('emd_mode')<p class="error">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label for="tn-fee" class="label">Tender fee (₹)</label>
                    <input id="tn-fee" type="text" inputmode="decimal" wire:model="tenderFee" class="input tabular-nums" autocomplete="off">
                    @error('tender_fee')<p class="error">{{ $message }}</p>@enderror
                </div>
            </div>
        </section>

        <section class="card" aria-labelledby="s-items">
            <div class="card-header flex-wrap gap-2">
                <h2 id="s-items" class="text-sm font-semibold text-slate-900">What we bid</h2>
                @if (count($rows) < $max) <button type="button" wire:click="addRow" class="btn-secondary btn-sm">Add an item</button> @endif
            </div>
            <div class="card-body space-y-3">
                @error('items')<p class="error">{{ $message }}</p>@enderror
                @foreach ($rows as $i => $row)
                    <div class="grid gap-3 rounded-lg border border-slate-200 p-3 sm:grid-cols-12" wire:key="tr-{{ $row['key'] }}">
                        <div class="sm:col-span-5">
                            @if (($row['item_id'] ?? '') !== '')
                                <span class="label">Item</span>
                                <div class="flex items-center justify-between gap-2 rounded-lg border border-slate-200 bg-slate-50 px-3 py-2 text-sm">
                                    <span class="truncate text-slate-900">{{ $row['item_label'] }}</span>
                                    <button type="button" wire:click="clearItem({{ $i }})" class="min-h-7 shrink-0 text-xs text-brand-700 hover:underline">Change</button>
                                </div>
                            @else
                                <label for="tr{{ $i }}-s" class="label">Find an item</label>
                                <input id="tr{{ $i }}-s" type="search" wire:model.live.debounce.300ms="rows.{{ $i }}.search" class="input" autocomplete="off" placeholder="Code, name or HSN…">
                                @if (! empty($results[$i]))
                                    <ul class="mt-1 divide-y divide-slate-100 rounded-lg border border-slate-200 text-sm">
                                        @foreach ($results[$i] as $hit)
                                            <li><button type="button" wire:click="pickItem({{ $i }}, {{ $hit['id'] }})" class="block min-h-7 w-full px-3 py-1.5 text-left hover:bg-slate-50">{{ $hit['label'] }}</button></li>
                                        @endforeach
                                    </ul>
                                @endif
                            @endif
                            @error("items.$i.item_id")<p class="error">{{ $message }}</p>@enderror
                        </div>
                        <div class="sm:col-span-2">
                            <label for="tr{{ $i }}-q" class="label">Quantity</label>
                            <input id="tr{{ $i }}-q" type="text" inputmode="decimal" wire:model.live.debounce.600ms="rows.{{ $i }}.quantity" class="input tabular-nums" autocomplete="off">
                            @error("items.$i.quantity")<p class="error">{{ $message }}</p>@enderror
                        </div>
                        <div class="sm:col-span-2">
                            <label for="tr{{ $i }}-u" class="label">Unit</label>
                            <select id="tr{{ $i }}-u" wire:model.live="rows.{{ $i }}.unit_id" class="input">
                                <option value="">—</option>
                                @foreach ($itemUnits[$i] ?? [] as $id => $name)<option value="{{ $id }}">{{ $name }}</option>@endforeach
                            </select>
                            @error("items.$i.unit_id")<p class="error">{{ $message }}</p>@enderror
                        </div>
                        <div class="sm:col-span-2">
                            <label for="tr{{ $i }}-r" class="label">Our rate (₹, before GST)</label>
                            <input id="tr{{ $i }}-r" type="text" inputmode="decimal" wire:model.live.debounce.600ms="rows.{{ $i }}.rate" class="input tabular-nums" autocomplete="off">
                            @error("items.$i.rate")<p class="error">{{ $message }}</p>@enderror
                        </div>
                        <div class="flex items-end sm:col-span-1">
                            @if (count($rows) > 1) <button type="button" wire:click="removeRow({{ $i }})" class="btn-ghost btn-sm text-rose-600">Remove</button> @endif
                        </div>
                        <div class="sm:col-span-5">
                            <label for="tr{{ $i }}-m" class="label">Make and model offered</label>
                            <input id="tr{{ $i }}-m" type="text" wire:model="rows.{{ $i }}.make_model" class="input" maxlength="150" autocomplete="off">
                            @error("items.$i.make_model")<p class="error">{{ $message }}</p>@enderror
                        </div>
                        <div class="sm:col-span-7">
                            <label for="tr{{ $i }}-c" class="label">Compliance with the specification</label>
                            <input id="tr{{ $i }}-c" type="text" wire:model="rows.{{ $i }}.specification" class="input" maxlength="500" autocomplete="off" placeholder="e.g. Complies in full; 3 years warranty + 5 years CMC">
                            @error("items.$i.specification")<p class="error">{{ $message }}</p>@enderror
                        </div>
                    </div>
                @endforeach

                <div class="rounded-lg bg-slate-50 px-4 py-3 text-sm" aria-live="polite">
                    <div class="flex flex-wrap justify-between gap-2"><span class="text-slate-600">Before GST</span><span class="tabular-nums">₹ {{ Format::number($preview['totals']['taxable'], 2) }}</span></div>
                    <div class="flex flex-wrap justify-between gap-2"><span class="text-slate-600">GST ({{ $preview['supply_type'] === 'inter' ? 'IGST' : ($preview['supply_type'] === 'intra' ? 'CGST + SGST' : 'choose the branch and the state') }})</span><span class="tabular-nums">₹ {{ Format::number($preview['totals']['tax'], 2) }}</span></div>
                    <div class="flex flex-wrap justify-between gap-2 border-t border-slate-200 pt-1 font-semibold text-slate-900"><span>Bid total</span><span class="tabular-nums">₹ {{ Format::number($preview['totals']['grand_total'], 2) }}</span></div>
                </div>

                <div>
                    <label for="tn-rem" class="label">Remarks</label>
                    <textarea id="tn-rem" rows="2" wire:model="remarks" class="input" maxlength="1000"></textarea>
                    @error('remarks')<p class="error">{{ $message }}</p>@enderror
                </div>
            </div>
        </section>

        <div class="flex justify-end gap-3">
            <a href="{{ route('tenders.index') }}" wire:navigate class="btn-secondary">Cancel</a>
            <button type="submit" class="btn-primary" wire:loading.attr="disabled">Save</button>
        </div>
    </form>
</div>

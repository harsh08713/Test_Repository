<div class="mx-auto max-w-5xl space-y-5">
    <div>
        <p class="text-sm text-slate-500"><a href="{{ route('procurement.rfqs.index') }}" wire:navigate class="hover:text-brand-700">Supplier quotations</a></p>
        <h1 class="mt-1 text-2xl font-semibold text-slate-900">{{ $editing ? 'Change' : 'New' }} request for quotation</h1>
        <p class="mt-1 text-sm text-slate-500">The same lines go to every supplier you ask. Once sent, the lines are fixed; you then record what each supplier quotes.</p>
    </div>

    @error('form')<div class="rounded-lg border border-rose-200 bg-rose-50 px-3 py-2 text-sm text-rose-700" role="alert">{{ $message }}</div>@enderror

    <form wire:submit="save" class="space-y-5" novalidate>
        <section class="card" aria-labelledby="s-head">
            <div class="card-header"><h2 id="s-head" class="text-sm font-semibold text-slate-900">For where and by when</h2></div>
            <div class="card-body grid gap-4 sm:grid-cols-3">
                <div>
                    <label for="rfq-loc" class="label">Branch</label>
                    <select id="rfq-loc" wire:model="locationId" class="input" @disabled($requisitionId !== '')>
                        <option value="">Select…</option>
                        @foreach ($branches as $id => $name)<option value="{{ $id }}">{{ $name }}</option>@endforeach
                    </select>
                    @error('location_id')<p class="error">{{ $message }}</p>@enderror
                    @error('purchase_requisition_id')<p class="error">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label for="rfq-reply" class="label">Suppliers to answer by</label>
                    <input id="rfq-reply" type="date" wire:model="replyBy" class="input">
                    @error('reply_by')<p class="error">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label for="rfq-need" class="label">Goods needed by <span class="font-normal text-slate-500">(optional)</span></label>
                    <input id="rfq-need" type="date" wire:model="neededBy" class="input">
                    @error('needed_by')<p class="error">{{ $message }}</p>@enderror
                </div>
                <div class="sm:col-span-3">
                    <label for="rfq-terms" class="label">What the suppliers are told <span class="font-normal text-slate-500">(delivery, payment, quality — printed on the request)</span></label>
                    <textarea id="rfq-terms" rows="2" wire:model="terms" class="input" maxlength="2000"></textarea>
                    @error('terms')<p class="error">{{ $message }}</p>@enderror
                </div>
            </div>
        </section>

        <section class="card" aria-labelledby="s-items">
            <div class="card-header flex-wrap gap-2">
                <h2 id="s-items" class="text-sm font-semibold text-slate-900">Items to be priced</h2>
                @if (count($rows) < $max) <button type="button" wire:click="addRow" class="btn-secondary btn-sm">Add an item</button> @endif
            </div>
            <div class="card-body space-y-3">
                @error('items')<p class="error">{{ $message }}</p>@enderror
                @foreach ($rows as $i => $row)
                    <div class="grid gap-3 rounded-lg border border-slate-200 p-3 sm:grid-cols-12" wire:key="fr-{{ $row['key'] }}">
                        <div class="sm:col-span-4">
                            @if (($row['item_id'] ?? '') !== '')
                                <span class="label">Item</span>
                                <div class="flex items-center justify-between gap-2 rounded-lg border border-slate-200 bg-slate-50 px-3 py-2 text-sm">
                                    <span class="truncate text-slate-900">{{ $row['item_label'] }}</span>
                                    <button type="button" wire:click="clearItem({{ $i }})" class="min-h-7 shrink-0 text-xs text-brand-700 hover:underline">Change</button>
                                </div>
                                @if (($row['requisition_item_id'] ?? '') !== '' && isset($requisitionNumbers[(int) $row['requisition_item_id']]))
                                    <p class="mt-1 text-xs text-slate-500">For requisition {{ $requisitionNumbers[(int) $row['requisition_item_id']] }}</p>
                                @endif
                            @else
                                <label for="fr{{ $i }}-s" class="label">Find an item</label>
                                <input id="fr{{ $i }}-s" type="search" wire:model.live.debounce.300ms="rows.{{ $i }}.search" class="input" autocomplete="off" placeholder="Code, name or HSN…">
                                @if (! empty($results[$i]))
                                    <ul class="mt-1 divide-y divide-slate-100 rounded-lg border border-slate-200 text-sm">
                                        @foreach ($results[$i] as $hit)
                                            <li><button type="button" wire:click="pickItem({{ $i }}, {{ $hit['id'] }})" class="block min-h-7 w-full px-3 py-1.5 text-left hover:bg-slate-50">{{ $hit['label'] }}</button></li>
                                        @endforeach
                                    </ul>
                                @endif
                            @endif
                            @error("items.$i.item_id")<p class="error">{{ $message }}</p>@enderror
                            @error("items.$i.requisition_item_id")<p class="error">{{ $message }}</p>@enderror
                        </div>
                        <div class="sm:col-span-2">
                            <label for="fr{{ $i }}-q" class="label">Quantity</label>
                            <input id="fr{{ $i }}-q" type="text" inputmode="decimal" wire:model="rows.{{ $i }}.quantity" class="input tabular-nums" autocomplete="off">
                            @error("items.$i.quantity")<p class="error">{{ $message }}</p>@enderror
                        </div>
                        <div class="sm:col-span-2">
                            <label for="fr{{ $i }}-u" class="label">Unit</label>
                            <select id="fr{{ $i }}-u" wire:model="rows.{{ $i }}.unit_id" class="input">
                                <option value="">—</option>
                                @foreach ($itemUnits[$i] ?? [] as $id => $name)<option value="{{ $id }}">{{ $name }}</option>@endforeach
                            </select>
                            @error("items.$i.unit_id")<p class="error">{{ $message }}</p>@enderror
                        </div>
                        <div class="sm:col-span-3">
                            <label for="fr{{ $i }}-n" class="label">Specification for the supplier</label>
                            <input id="fr{{ $i }}-n" type="text" wire:model="rows.{{ $i }}.notes" class="input" maxlength="300" autocomplete="off">
                            @error("items.$i.notes")<p class="error">{{ $message }}</p>@enderror
                        </div>
                        <div class="flex items-end sm:col-span-1">
                            @if (count($rows) > 1) <button type="button" wire:click="removeRow({{ $i }})" class="btn-ghost btn-sm text-rose-600">Remove</button> @endif
                        </div>
                    </div>
                @endforeach
            </div>
        </section>

        <section class="card" aria-labelledby="s-sup">
            <div class="card-header"><h2 id="s-sup" class="text-sm font-semibold text-slate-900">Suppliers to ask</h2></div>
            <div class="card-body space-y-3">
                @error('suppliers')<p class="error">{{ $message }}</p>@enderror
                @if ($invited !== [])
                    <ul class="flex flex-wrap gap-2">
                        @foreach ($invited as $i => $s)
                            <li class="flex items-center gap-2 rounded-full border border-slate-200 bg-slate-50 py-1 pl-3 pr-1 text-sm" wire:key="inv-{{ $s['id'] }}">
                                {{ $s['name'] }}
                                <button type="button" wire:click="dropSupplier({{ $i }})" class="min-h-7 min-w-7 rounded-full text-slate-500 hover:bg-slate-200 hover:text-rose-600" aria-label="Do not ask {{ $s['name'] }}">×</button>
                            </li>
                        @endforeach
                    </ul>
                @else
                    <p class="text-sm text-slate-500">Nobody yet. Ask at least two suppliers for a real comparison.</p>
                @endif
                @if (count($invited) < $maxSuppliers)
                    <div class="max-w-md">
                        <label for="rfq-sup" class="label">Find a supplier</label>
                        <input id="rfq-sup" type="search" wire:model.live.debounce.300ms="supplierSearch" class="input" autocomplete="off" placeholder="Name or code…">
                        @if ($supplierResults->isNotEmpty())
                            <ul class="mt-1 divide-y divide-slate-100 rounded-lg border border-slate-200 text-sm">
                                @foreach ($supplierResults as $hit)
                                    <li><button type="button" wire:click="pickSupplier({{ $hit->id }})" class="block min-h-7 w-full px-3 py-1.5 text-left hover:bg-slate-50">{{ $hit->name }}</button></li>
                                @endforeach
                            </ul>
                        @endif
                    </div>
                @endif
                <div>
                    <label for="rfq-rem" class="label">Internal notes <span class="font-normal text-slate-500">(not printed)</span></label>
                    <textarea id="rfq-rem" rows="2" wire:model="remarks" class="input" maxlength="1000"></textarea>
                    @error('remarks')<p class="error">{{ $message }}</p>@enderror
                </div>
            </div>
        </section>

        <div class="flex justify-end gap-3">
            <a href="{{ route('procurement.rfqs.index') }}" wire:navigate class="btn-secondary">Cancel</a>
            <button type="submit" class="btn-primary" wire:loading.attr="disabled">Save as draft</button>
        </div>
    </form>
</div>

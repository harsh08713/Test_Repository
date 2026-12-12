<div class="mx-auto max-w-5xl space-y-5">
    <div>
        <p class="text-sm text-slate-500"><a href="{{ route('procurement.requisitions.index') }}" wire:navigate class="hover:text-brand-700">Purchase requisitions</a></p>
        <h1 class="mt-1 text-2xl font-semibold text-slate-900">{{ $editing ? 'Change' : 'New' }} purchase requisition</h1>
        <p class="mt-1 text-sm text-slate-500">Ask for what your department needs. Someone else approves it, then Purchase orders it.</p>
    </div>

    @error('form')<div class="rounded-lg border border-rose-200 bg-rose-50 px-3 py-2 text-sm text-rose-700" role="alert">{{ $message }}</div>@enderror

    <form wire:submit="save" class="space-y-5" novalidate>
        <section class="card" aria-labelledby="s-head">
            <div class="card-header"><h2 id="s-head" class="text-sm font-semibold text-slate-900">What and when</h2></div>
            <div class="card-body grid gap-4 sm:grid-cols-2">
                <div>
                    <label for="rq-loc" class="label">Wanted at branch</label>
                    <select id="rq-loc" wire:model="locationId" class="input">
                        <option value="">Select…</option>
                        @foreach ($branches as $id => $name)<option value="{{ $id }}">{{ $name }}</option>@endforeach
                    </select>
                    @error('location_id')<p class="error">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label for="rq-dep" class="label">Department</label>
                    <select id="rq-dep" wire:model="departmentId" class="input">
                        <option value="">—</option>
                        @foreach ($departments as $id => $name)<option value="{{ $id }}">{{ $name }}</option>@endforeach
                    </select>
                    @error('department_id')<p class="error">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label for="rq-need" class="label">Needed by</label>
                    <input id="rq-need" type="date" wire:model="neededBy" class="input">
                    @error('needed_by')<p class="error">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label for="rq-pri" class="label">Priority</label>
                    <select id="rq-pri" wire:model="priority" class="input"><option value="normal">Normal</option><option value="urgent">Urgent</option></select>
                    @error('priority')<p class="error">{{ $message }}</p>@enderror
                </div>
                <div class="sm:col-span-2">
                    <label for="rq-purpose" class="label">What is it for?</label>
                    <textarea id="rq-purpose" rows="2" wire:model="purpose" class="input" maxlength="1000"></textarea>
                    @error('purpose')<p class="error">{{ $message }}</p>@enderror
                </div>
            </div>
        </section>

        <section class="card" aria-labelledby="s-items">
            <div class="card-header flex-wrap gap-2">
                <h2 id="s-items" class="text-sm font-semibold text-slate-900">Items</h2>
                <div class="flex flex-wrap gap-2">
                    @unless ($editing)
                        <button type="button" wire:click="suggest('reorder')" class="btn-secondary btn-sm">From reorder list</button>
                        <button type="button" wire:click="suggest('plan')" class="btn-secondary btn-sm">From material plan</button>
                    @endunless
                    @if (count($rows) < $max) <button type="button" wire:click="addRow" class="btn-secondary btn-sm">Add an item</button> @endif
                </div>
            </div>
            <div class="card-body space-y-3">
                @error('items')<p class="error">{{ $message }}</p>@enderror
                @foreach ($rows as $i => $row)
                    <div class="grid gap-3 rounded-lg border border-slate-200 p-3 sm:grid-cols-12" wire:key="rr-{{ $row['key'] }}">
                        <div class="sm:col-span-4">
                            @if (($row['item_id'] ?? '') !== '')
                                <span class="label">Item</span>
                                <div class="flex items-center justify-between gap-2 rounded-lg border border-slate-200 bg-slate-50 px-3 py-2 text-sm">
                                    <span class="truncate text-slate-900">{{ $row['item_label'] }}</span>
                                    <button type="button" wire:click="clearItem({{ $i }})" class="min-h-7 shrink-0 text-xs text-brand-700 hover:underline">Change</button>
                                </div>
                            @else
                                <label for="rr{{ $i }}-s" class="label">Find an item</label>
                                <input id="rr{{ $i }}-s" type="search" wire:model.live.debounce.300ms="rows.{{ $i }}.search" class="input" autocomplete="off" placeholder="Code, name or HSN…">
                                @if (! empty($results[$i]))
                                    <ul class="mt-1 divide-y divide-slate-100 rounded-lg border border-slate-200 text-sm">
                                        @foreach ($results[$i] as $hit)
                                            <li><button type="button" wire:click="pickItem({{ $i }}, {{ $hit['id'] }})" class="block w-full px-3 py-1.5 text-left hover:bg-slate-50">{{ $hit['label'] }}</button></li>
                                        @endforeach
                                    </ul>
                                @endif
                            @endif
                            @error("items.$i.item_id")<p class="error">{{ $message }}</p>@enderror
                        </div>
                        <div class="sm:col-span-2">
                            <label for="rr{{ $i }}-q" class="label">Quantity</label>
                            <input id="rr{{ $i }}-q" type="text" inputmode="decimal" wire:model="rows.{{ $i }}.quantity" class="input tabular-nums" autocomplete="off">
                            @error("items.$i.quantity")<p class="error">{{ $message }}</p>@enderror
                        </div>
                        <div class="sm:col-span-2">
                            <label for="rr{{ $i }}-u" class="label">Unit</label>
                            <select id="rr{{ $i }}-u" wire:model="rows.{{ $i }}.unit_id" class="input">
                                <option value="">—</option>
                                @foreach ($itemUnits[$i] ?? [] as $id => $name)<option value="{{ $id }}">{{ $name }}</option>@endforeach
                            </select>
                            @error("items.$i.unit_id")<p class="error">{{ $message }}</p>@enderror
                        </div>
                        <div class="sm:col-span-3">
                            <label for="rr{{ $i }}-n" class="label">Note</label>
                            <input id="rr{{ $i }}-n" type="text" wire:model="rows.{{ $i }}.notes" class="input" maxlength="300" autocomplete="off">
                            @error("items.$i.notes")<p class="error">{{ $message }}</p>@enderror
                        </div>
                        <div class="flex items-end sm:col-span-1">
                            @if (count($rows) > 1) <button type="button" wire:click="removeRow({{ $i }})" class="btn-ghost btn-sm text-rose-600">Remove</button> @endif
                        </div>
                    </div>
                @endforeach
                <div>
                    <label for="rq-rem" class="label">Remarks</label>
                    <textarea id="rq-rem" rows="2" wire:model="remarks" class="input" maxlength="1000"></textarea>
                    @error('remarks')<p class="error">{{ $message }}</p>@enderror
                </div>
            </div>
        </section>

        <div class="flex justify-end gap-3">
            <a href="{{ route('procurement.requisitions.index') }}" wire:navigate class="btn-secondary">Cancel</a>
            <button type="submit" class="btn-primary" wire:loading.attr="disabled">Save as draft</button>
        </div>
    </form>
</div>

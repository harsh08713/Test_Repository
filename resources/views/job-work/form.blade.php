<div class="mx-auto max-w-4xl space-y-5">
    <div>
        <p class="text-sm text-slate-500"><a href="{{ route('job-work.index') }}" wire:navigate class="hover:text-brand-700">Job work</a></p>
        <h1 class="mt-1 text-2xl font-semibold text-slate-900">{{ $editingNumber ? 'Change '.$editingNumber : 'New job work order' }}</h1>
        <p class="mt-1 text-sm text-slate-500">What goes to the job worker and what comes back. Quantities are in each item’s base unit. Nothing leaves stock until material is sent from the order’s page.</p>
    </div>

    @error('form')<div class="rounded-lg border border-rose-200 bg-rose-50 px-3 py-2 text-sm text-rose-700" role="alert">{{ $message }}</div>@enderror

    <form wire:submit="save" class="space-y-5">
        <section class="card" aria-labelledby="jw-head">
            <div class="card-header"><h2 id="jw-head" class="text-sm font-semibold text-slate-900">The order</h2></div>
            <div class="card-body grid gap-4 sm:grid-cols-2">
                <div>
                    <label for="jw-branch" class="label">Branch</label>
                    <select id="jw-branch" wire:model="form.location_id" class="input">
                        <option value="">Choose…</option>
                        @foreach ($branches as $id => $name)<option value="{{ $id }}">{{ $name }}</option>@endforeach
                    </select>
                    @error('location_id')<p class="error">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label for="jw-supplier" class="label">Job worker</label>
                    <select id="jw-supplier" wire:model="form.supplier_ledger_id" class="input">
                        <option value="">Choose an approved supplier…</option>
                        @foreach ($suppliers as $id => $name)<option value="{{ $id }}">{{ $name }}</option>@endforeach
                    </select>
                    @error('supplier_ledger_id')<p class="error">{{ $message }}</p>@enderror
                </div>
                <div class="sm:col-span-2">
                    <label for="jw-process" class="label">Process</label>
                    <input id="jw-process" type="text" wire:model="form.process" class="input" maxlength="120" placeholder="e.g. Zinc plating, CNC machining, heat treatment" autocomplete="off">
                    @error('process')<p class="error">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label for="jw-output" class="label">Comes back as</label>
                    <select id="jw-output" wire:model="form.output_item_id" class="input">
                        <option value="">Choose the processed item…</option>
                        @foreach ($itemOptions as $id => $name)<option value="{{ $id }}">{{ $name }}</option>@endforeach
                    </select>
                    @error('output_item_id')<p class="error">{{ $message }}</p>@enderror
                    <p class="help">For rework, the same item that is sent.</p>
                </div>
                <div class="grid grid-cols-2 gap-3">
                    <div>
                        <label for="jw-expected" class="label">Expected back</label>
                        <input id="jw-expected" type="text" inputmode="decimal" wire:model="form.expected_quantity" class="input" autocomplete="off">
                        @error('expected_quantity')<p class="error">{{ $message }}</p>@enderror
                    </div>
                    <div>
                        <label for="jw-rate" class="label">Job charge per unit (₹)</label>
                        <input id="jw-rate" type="text" inputmode="decimal" wire:model="form.rate" class="input" autocomplete="off" placeholder="0">
                        @error('rate')<p class="error">{{ $message }}</p>@enderror
                    </div>
                </div>
                <div>
                    <label for="jw-date" class="label">Order date</label>
                    <input id="jw-date" type="date" wire:model="form.order_date" class="input">
                    @error('order_date')<p class="error">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label for="jw-expdate" class="label">Expected back by <span class="font-normal text-slate-500">(optional)</span></label>
                    <input id="jw-expdate" type="date" wire:model="form.expected_date" class="input">
                    @error('expected_date')<p class="error">{{ $message }}</p>@enderror
                    <p class="help">Blank: today plus the job worker’s lead time.</p>
                </div>
                <div class="sm:col-span-2">
                    <label for="jw-remarks" class="label">Remarks <span class="font-normal text-slate-500">(optional)</span></label>
                    <textarea id="jw-remarks" wire:model="form.remarks" rows="2" class="input"></textarea>
                    @error('remarks')<p class="error">{{ $message }}</p>@enderror
                </div>
            </div>
        </section>

        <section class="card" aria-labelledby="jw-lines">
            <div class="card-header">
                <h2 id="jw-lines" class="text-sm font-semibold text-slate-900">What is sent</h2>
                <button type="button" wire:click="addLine" class="btn-secondary btn-sm">Add an item</button>
            </div>
            <div class="card-body space-y-3">
                @error('lines')<p class="error" role="alert">{{ $message }}</p>@enderror
                @foreach ($lines as $i => $line)
                    <div class="grid gap-2 sm:grid-cols-[3fr_1fr_auto]" wire:key="jwl-{{ $i }}">
                        <div>
                            <label for="jwl-item-{{ $i }}" class="sr-only">Item {{ $i + 1 }}</label>
                            <select id="jwl-item-{{ $i }}" wire:model="lines.{{ $i }}.item_id" class="input">
                                <option value="">Choose an item…</option>
                                @foreach ($itemOptions as $id => $name)<option value="{{ $id }}">{{ $name }}</option>@endforeach
                            </select>
                            @error("lines.$i.item_id")<p class="error">{{ $message }}</p>@enderror
                        </div>
                        <div>
                            <label for="jwl-qty-{{ $i }}" class="sr-only">Quantity to send</label>
                            <input id="jwl-qty-{{ $i }}" type="text" inputmode="decimal" wire:model="lines.{{ $i }}.planned_quantity" class="input" placeholder="Quantity" autocomplete="off">
                            @error("lines.$i.planned_quantity")<p class="error">{{ $message }}</p>@enderror
                        </div>
                        <button type="button" wire:click="removeLine({{ $i }})" class="btn-ghost" aria-label="Remove item {{ $i + 1 }}">Remove</button>
                    </div>
                @endforeach
                <p class="help">How much of each one processed unit takes is worked out from these quantities and the quantity expected back, and fixed when the order is saved.</p>
            </div>
        </section>

        <div class="flex justify-end gap-2">
            <a href="{{ route('job-work.index') }}" wire:navigate class="btn-ghost">Back</a>
            <button type="submit" class="btn-primary" wire:loading.attr="disabled">Save the order</button>
        </div>
    </form>
</div>

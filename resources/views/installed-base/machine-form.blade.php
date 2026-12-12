<div class="mx-auto max-w-4xl space-y-5">
    <div>
        <p class="text-sm text-slate-500"><a href="{{ route('installed-base.machines.index') }}" wire:navigate class="hover:text-brand-700">Installed base</a></p>
        <h1 class="mt-1 text-2xl font-semibold text-slate-900">{{ $editing ? 'Correct the machine' : 'Record a machine at a customer' }}</h1>
        <p class="mt-1 text-sm text-slate-500">Ours or another make. The installation date, warranty and CMC tell the sales team when to call.</p>
    </div>

    @error('form')<div class="rounded-lg border border-rose-200 bg-rose-50 px-3 py-2 text-sm text-rose-700" role="alert">{{ $message }}</div>@enderror

    <form wire:submit="save" class="space-y-5" novalidate>
        <section class="card" aria-labelledby="s-where">
            <div class="card-header"><h2 id="s-where" class="text-sm font-semibold text-slate-900">Where it stands</h2></div>
            <div class="card-body grid gap-4 sm:grid-cols-2">
                <div>
                    @if ($customerId !== '')
                        <span class="label">Customer</span>
                        <div class="flex items-center justify-between gap-2 rounded-lg border border-slate-200 bg-slate-50 px-3 py-2 text-sm">
                            <span class="truncate text-slate-900">{{ $customerLabel }}</span>
                            <button type="button" wire:click="clearCustomer" class="min-h-7 shrink-0 text-xs text-brand-700 hover:underline">Change</button>
                        </div>
                    @else
                        <label for="mf-cust" class="label">Customer</label>
                        <input id="mf-cust" type="search" wire:model.live.debounce.300ms="customerSearch" class="input" autocomplete="off" placeholder="Search approved customers…">
                        @if ($customers !== [])
                            <ul class="mt-1 divide-y divide-slate-100 rounded-lg border border-slate-200 text-sm">
                                @foreach ($customers as $c)<li><button type="button" wire:click="pickCustomer({{ $c['id'] }})" class="block min-h-7 w-full px-3 py-1.5 text-left hover:bg-slate-50">{{ $c['name'] }}</button></li>@endforeach
                            </ul>
                        @endif
                    @endif
                    @error('customer_ledger_id')<p class="error">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label for="mf-loc" class="label">Looked after by branch</label>
                    <select id="mf-loc" wire:model="locationId" class="input">
                        <option value="">Select…</option>
                        @foreach ($branches as $id => $name)<option value="{{ $id }}">{{ $name }}</option>@endforeach
                    </select>
                    @error('location_id')<p class="error">{{ $message }}</p>@enderror
                </div>
                <div class="sm:col-span-2">
                    <label for="mf-dept" class="label">Department / room <span class="font-normal text-slate-500">(optional)</span></label>
                    <input id="mf-dept" type="text" wire:model="department" class="input" maxlength="120" placeholder="e.g. OT 2, Cardiac ICU, Radiology">
                    @error('department')<p class="error">{{ $message }}</p>@enderror
                </div>
            </div>
        </section>

        <section class="card" aria-labelledby="s-what">
            <div class="card-header"><h2 id="s-what" class="text-sm font-semibold text-slate-900">The machine</h2></div>
            <div class="card-body grid gap-4 sm:grid-cols-2">
                <div class="sm:col-span-2">
                    @if ($itemId !== '')
                        <span class="label">Our product</span>
                        <div class="flex items-center justify-between gap-2 rounded-lg border border-slate-200 bg-slate-50 px-3 py-2 text-sm">
                            <span class="truncate text-slate-900">{{ $itemLabel }}</span>
                            <button type="button" wire:click="clearItem" class="min-h-7 shrink-0 text-xs text-brand-700 hover:underline">Change</button>
                        </div>
                    @else
                        <label for="mf-item" class="label">Our product <span class="font-normal text-slate-500">(leave blank for another make)</span></label>
                        <input id="mf-item" type="search" wire:model.live.debounce.300ms="itemSearch" class="input" autocomplete="off" placeholder="Code or name…">
                        @if ($items !== [])
                            <ul class="mt-1 divide-y divide-slate-100 rounded-lg border border-slate-200 text-sm">
                                @foreach ($items as $i)<li><button type="button" wire:click="pickItem({{ $i['id'] }})" class="block min-h-7 w-full px-3 py-1.5 text-left hover:bg-slate-50">{{ $i['label'] }}</button></li>@endforeach
                            </ul>
                        @endif
                    @endif
                    @error('item_id')<p class="error">{{ $message }}</p>@enderror
                </div>
                <div class="sm:col-span-2">
                    <label for="mf-desc" class="label">What it is</label>
                    <input id="mf-desc" type="text" wire:model="description" class="input" maxlength="200" placeholder="e.g. Mobile C-arm image intensifier">
                    @error('description')<p class="error">{{ $message }}</p>@enderror
                </div>
                <div><label for="mf-make" class="label">Make</label><input id="mf-make" type="text" wire:model="make" class="input" maxlength="80">@error('make')<p class="error">{{ $message }}</p>@enderror</div>
                <div><label for="mf-model" class="label">Model</label><input id="mf-model" type="text" wire:model="modelName" class="input" maxlength="80">@error('model')<p class="error">{{ $message }}</p>@enderror</div>
                <div><label for="mf-serial" class="label">Serial number</label><input id="mf-serial" type="text" wire:model="serialNo" class="input" maxlength="80" autocomplete="off">@error('serial_no')<p class="error">{{ $message }}</p>@enderror</div>
                <div class="flex items-end"><label class="flex min-h-7 items-center gap-2 text-sm"><input type="checkbox" wire:model="suppliedByUs"> Supplied by us</label></div>
            </div>
        </section>

        <section class="card" aria-labelledby="s-cover">
            <div class="card-header"><h2 id="s-cover" class="text-sm font-semibold text-slate-900">Installation and cover</h2></div>
            <div class="card-body grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                <div><label for="mf-inst" class="label">Installed on</label><input id="mf-inst" type="date" wire:model="installedOn" class="input">@error('installed_on')<p class="error">{{ $message }}</p>@enderror</div>
                <div><label for="mf-value" class="label">Price paid (₹, optional)</label><input id="mf-value" type="text" inputmode="decimal" wire:model="purchaseValue" class="input tabular-nums" autocomplete="off">@error('purchase_value')<p class="error">{{ $message }}</p>@enderror</div>
                <div><label for="mf-war" class="label">Warranty until</label><input id="mf-war" type="date" wire:model="warrantyUntil" class="input">@error('warranty_until')<p class="error">{{ $message }}</p>@enderror</div>
                <div>
                    <label for="mf-kind" class="label">Contract</label>
                    <select id="mf-kind" wire:model.live="coverKind" class="input">@foreach ($coverKinds as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach</select>
                    @error('cover_kind')<p class="error">{{ $message }}</p>@enderror
                </div>
                @if ($coverKind !== 'none')
                    <div><label for="mf-cover" class="label">Contract until</label><input id="mf-cover" type="date" wire:model="coverUntil" class="input">@error('cover_until')<p class="error">{{ $message }}</p>@enderror</div>
                @endif
                <div class="sm:col-span-2 lg:col-span-3"><label for="mf-rem" class="label">Remarks</label><textarea id="mf-rem" rows="2" wire:model="remarks" class="input" maxlength="1000"></textarea>@error('remarks')<p class="error">{{ $message }}</p>@enderror</div>
            </div>
        </section>

        <div class="flex justify-end gap-3">
            <a href="{{ route('installed-base.machines.index') }}" wire:navigate class="btn-secondary">Cancel</a>
            <button type="submit" class="btn-primary" wire:loading.attr="disabled">Save</button>
        </div>
    </form>
</div>

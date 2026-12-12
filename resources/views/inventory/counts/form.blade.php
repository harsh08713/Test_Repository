<div class="mx-auto max-w-3xl space-y-5">
    <div>
        <p class="text-sm text-slate-500"><a href="{{ route('inventory.counts.index') }}" wire:navigate class="hover:text-brand-700">Stock counts</a></p>
        <h1 class="mt-1 text-2xl font-semibold text-slate-900">Start a stock count</h1>
        <p class="mt-1 text-sm text-slate-500">When you save, the count copies what the books say is on hand at that moment. Start it when the store is quiet: stock that moves after that is not part of the count, and the review says how many lines moved.</p>
    </div>

    @error('form')<div class="rounded-lg border border-rose-200 bg-rose-50 px-3 py-2 text-sm text-rose-700" role="alert">{{ $message }}</div>@enderror

    <form wire:submit="save" class="card" novalidate>
        <div class="card-body grid gap-4 sm:grid-cols-2">
            <div>
                <label for="c-branch" class="label">Branch</label>
                <select id="c-branch" wire:model="locationId" class="input">
                    <option value="">Select…</option>
                    @foreach ($branches as $id => $name)<option value="{{ $id }}">{{ $name }}</option>@endforeach
                </select>
                @error('locationId')<p class="error">{{ $message }}</p>@enderror
            </div>

            <div>
                <label for="c-date" class="label">Date of the count</label>
                <input id="c-date" type="date" wire:model="countDate" class="input" max="{{ today()->toDateString() }}">
                @error('countDate')<p class="error">{{ $message }}</p>@enderror
            </div>

            <fieldset class="sm:col-span-2">
                <legend class="label">What to count</legend>
                <div class="mt-1 grid gap-2 sm:grid-cols-2">
                    @foreach ($scopes as $value => $label)
                        <label class="flex items-start gap-2 rounded-lg border border-slate-200 px-3 py-2 text-sm has-[:checked]:border-brand-400 has-[:checked]:bg-brand-50">
                            <input type="radio" wire:model.live="scope" value="{{ $value }}" class="mt-0.5">
                            <span>{{ $label }}</span>
                        </label>
                    @endforeach
                </div>
                @error('scope')<p class="error">{{ $message }}</p>@enderror
            </fieldset>

            @if ($scope === 'group')
                <div class="sm:col-span-2">
                    <label for="c-group" class="label">Item group</label>
                    <select id="c-group" wire:model="itemGroupId" class="input">
                        <option value="">Select…</option>
                        @foreach ($groups as $id => $name)<option value="{{ $id }}">{{ $name }}</option>@endforeach
                    </select>
                    <p class="help">Its sub-groups are counted too.</p>
                    @error('itemGroupId')<p class="error">{{ $message }}</p>@enderror
                </div>
            @endif

            @if ($scope === 'cycle')
                <div>
                    <label for="c-days" class="label">Not counted for (days)</label>
                    <input id="c-days" type="text" inputmode="numeric" wire:model="cycleDays" class="input tabular-nums">
                    <p class="help">Items never counted come first, then those counted longest ago.</p>
                    @error('cycleDays')<p class="error">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label for="c-max" class="label">At most this many items</label>
                    <input id="c-max" type="text" inputmode="numeric" wire:model="maxItems" class="input tabular-nums">
                    @error('maxItems')<p class="error">{{ $message }}</p>@enderror
                </div>
            @endif

            <div class="sm:col-span-2">
                <label class="flex items-start gap-2 text-sm">
                    <input type="checkbox" wire:model="blind" class="mt-0.5">
                    <span><span class="font-medium text-slate-900">Blind count</span> — the count page does not show what the books say until counting is finished, so people count what is there rather than confirm a figure.</span>
                </label>
            </div>

            <div class="sm:col-span-2">
                <label for="c-remarks" class="label">Remarks (optional)</label>
                <textarea id="c-remarks" wire:model="remarks" rows="2" class="input" maxlength="1000"></textarea>
                @error('remarks')<p class="error">{{ $message }}</p>@enderror
            </div>
        </div>
        <div class="flex justify-end gap-2 border-t border-slate-200 px-5 py-3">
            <a href="{{ route('inventory.counts.index') }}" wire:navigate class="btn-secondary">Cancel</a>
            <button type="submit" class="btn-primary" wire:loading.attr="disabled">Start the count</button>
        </div>
    </form>
</div>

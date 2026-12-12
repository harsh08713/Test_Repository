<div class="space-y-5">
    <div class="max-w-3xl">
        <h1 class="text-2xl font-semibold text-slate-900">Phone tabs</h1>
        <p class="mt-1 text-sm text-slate-500">On a phone or tablet, four screens sit in a bar at the bottom of every page, with <strong class="font-semibold text-slate-700">Menu</strong> for everything else. Choose the four you use most. Only screens on your own menu can be chosen; if you lose the right to one, its tab drops off by itself.</p>
    </div>

    <x-status />

    <div class="grid gap-5 lg:grid-cols-[minmax(0,1fr)_22rem]">
        <form wire:submit="save" class="card">
            <div class="card-header"><h2 class="text-sm font-semibold text-slate-900">Your tabs, left to right</h2></div>
            <div class="card-body space-y-4">
                @error('picks')<div class="rounded-lg border border-rose-200 bg-rose-50 px-3 py-2 text-sm text-rose-700" role="alert">{{ $message }}</div>@enderror

                <div class="grid gap-4 sm:grid-cols-2">
                    @foreach ($picks as $i => $pick)
                        <div wire:key="pick-{{ $i }}">
                            <label for="tab-{{ $i }}" class="label">Tab {{ $i + 1 }}</label>
                            <select id="tab-{{ $i }}" wire:model.live="picks.{{ $i }}" class="input">
                                <option value="">Leave empty</option>
                                @foreach ($choices as $section)
                                    <optgroup label="{{ $section['section'] }}">
                                        @foreach ($section['items'] as $key => $label)
                                            <option value="{{ $key }}">{{ $label }}</option>
                                        @endforeach
                                    </optgroup>
                                @endforeach
                            </select>
                            @error('picks.'.$i)<p class="error">{{ $message }}</p>@enderror
                        </div>
                    @endforeach
                </div>

                <div class="flex flex-wrap items-center gap-2">
                    <button type="submit" class="btn-primary">Save my tabs</button>
                    @if ($ownChoice)
                        <button type="button" wire:click="useStandard" class="btn-secondary">Go back to the standard tabs</button>
                    @endif
                </div>
            </div>
        </form>

        <div class="space-y-4">
            <div class="card">
                <div class="card-header"><h2 class="text-sm font-semibold text-slate-900">How the bar will look</h2></div>
                <div class="card-body">
                    @if ($preview === [])
                        <p class="text-sm text-slate-500">No screen chosen yet.</p>
                    @else
                        @include('layouts.partials.app-tabs', ['tabs' => $preview, 'preview' => true])
                    @endif
                </div>
            </div>
            <div class="card">
                <div class="card-header"><h2 class="text-sm font-semibold text-slate-900">The standard tabs for you</h2></div>
                <div class="card-body space-y-3">
                    <p class="text-sm text-slate-500">What you get when you have not chosen: Home, then the screens of your everyday work.</p>
                    @include('layouts.partials.app-tabs', ['tabs' => $standard, 'preview' => true])
                </div>
            </div>
        </div>
    </div>
</div>

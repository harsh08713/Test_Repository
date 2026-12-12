{{-- The "log a call" form (LogsCalls). $idp keeps the field ids apart when two forms could be on one page. --}}
@php
    use App\Modules\Calls\Models\PhoneCall;
    $idp ??= 'lc';
    $direction = $entry['direction'] ?? 'outgoing';
@endphp
<form wire:submit="saveCall" class="space-y-3 rounded-lg border border-brand-200 bg-brand-50/40 p-4" data-testid="log-call-form">
    <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
        <div>
            <label for="{{ $idp }}-direction" class="label">Call</label>
            <select id="{{ $idp }}-direction" wire:model.live="entry.direction" class="input">
                @foreach (PhoneCall::DIRECTIONS as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach
            </select>
        </div>
        <div>
            <label for="{{ $idp }}-outcome" class="label">What happened</label>
            <select id="{{ $idp }}-outcome" wire:model="entry.outcome" class="input">
                @foreach (PhoneCall::OUTCOMES_FOR[$direction] ?? [] as $key)<option value="{{ $key }}">{{ PhoneCall::OUTCOMES[$key] }}</option>@endforeach
            </select>
            @error('entry.outcome')<p class="error">{{ $message }}</p>@enderror
        </div>
        <div>
            <label for="{{ $idp }}-phone" class="label">Number</label>
            <input id="{{ $idp }}-phone" type="tel" wire:model="entry.phone" class="input" autocomplete="off" inputmode="tel" placeholder="98250 12345">
            @error('entry.phone')<p class="error">{{ $message }}</p>@enderror
        </div>
        <div>
            <label for="{{ $idp }}-duration" class="label">Talk time <span class="font-normal text-slate-500">(min:sec)</span></label>
            <input id="{{ $idp }}-duration" type="text" wire:model="entry.duration" class="input" autocomplete="off" inputmode="numeric" placeholder="3:20">
            @error('entry.duration')<p class="error">{{ $message }}</p>@enderror
        </div>
        <div>
            <label for="{{ $idp }}-when" class="label">When</label>
            <input id="{{ $idp }}-when" type="datetime-local" wire:model="entry.started_at" class="input">
            @error('entry.started_at')<p class="error">{{ $message }}</p>@enderror
        </div>
        <div>
            <label for="{{ $idp }}-channel" class="label">On</label>
            <select id="{{ $idp }}-channel" wire:model="entry.channel" class="input">
                @foreach (PhoneCall::CHANNELS as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach
            </select>
        </div>
        <div class="sm:col-span-2">
            <label for="{{ $idp }}-notes" class="label">Notes <span class="font-normal text-slate-500">(optional)</span></label>
            <input id="{{ $idp }}-notes" type="text" wire:model="entry.notes" class="input" maxlength="1000" autocomplete="off">
            @error('entry.notes')<p class="error">{{ $message }}</p>@enderror
        </div>
    </div>
    @error('entry.lead_id')<p class="error">{{ $message }}</p>@enderror
    @error('entry.direction')<p class="error">{{ $message }}</p>@enderror
    <p class="text-xs text-slate-500">A call that got through counts as contact with the lead (a new lead becomes contacted). Plan the next step on the lead itself.</p>
    <div class="flex flex-wrap gap-2">
        <button type="submit" class="btn-primary" wire:loading.attr="disabled" wire:target="saveCall">Save the call</button>
        <button type="button" class="btn-secondary" wire:click="cancelLog">Cancel</button>
    </div>
</form>

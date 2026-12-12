@php
    use App\Modules\Calls\Models\PhoneCall;
    use App\Modules\Calls\Support\PhoneNumber;
    use App\Modules\Shared\Support\Format;

    $tone = ['connected' => 'bg-emerald-100 text-emerald-800', 'missed' => 'bg-rose-100 text-rose-800', 'rejected' => 'bg-rose-100 text-rose-800',
        'not_answered' => 'bg-amber-100 text-amber-800', 'busy' => 'bg-amber-100 text-amber-800'];
@endphp
<div class="space-y-5">
    <div class="flex flex-wrap items-center justify-between gap-3">
        <div class="max-w-3xl">
            <h1 class="text-2xl font-semibold text-slate-900">Calls</h1>
            <p class="mt-1 text-sm text-slate-500">Calls made and received — yours, and those of the people you manage. A missed call stays on the call-back list until a later call with the number gets through.</p>
        </div>
        <div class="flex flex-wrap gap-2">
            @if ($canLog)<button type="button" class="btn-primary" wire:click="openLog">Log a call</button>@endif
            <a href="{{ route('calls.dashboard') }}" wire:navigate class="btn-secondary">Call dashboard</a>
        </div>
    </div>

    @if ($notice !== '')<p class="rounded-md bg-emerald-50 px-4 py-2 text-sm text-emerald-800" aria-live="polite">{{ $notice }}</p>@endif
    @if ($logging)
        @include('calls.partials.log-form', ['idp' => 'cl'])
    @endif

    <div class="card">
        <div class="card-header flex-wrap gap-2">
            <x-filters :values="[$show === 'all' ? '' : $show, $person, $direction, $outcome, $from, $to]" id="call-filters">
            <x-slot:primary>
                <label for="cl-q" class="sr-only">Number</label>
                <input id="cl-q" type="search" wire:model.live.debounce.400ms="search" class="input w-full sm:w-40" placeholder="Number" inputmode="tel" autocomplete="off">
            </x-slot:primary>
            <label for="cl-show" class="sr-only">Show</label>
            <select id="cl-show" wire:model.live="show" class="input w-full sm:w-48">@foreach ($shows as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach</select>
            @if (count($people) > 1)
                <label for="cl-person" class="sr-only">Person</label>
                <select id="cl-person" wire:model.live="person" class="input w-full sm:w-44"><option value="">Everyone</option>@foreach ($people as $id => $name)<option value="{{ $id }}">{{ $name }}</option>@endforeach</select>
            @endif
            <label for="cl-direction" class="sr-only">Direction</label>
            <select id="cl-direction" wire:model.live="direction" class="input w-full sm:w-36"><option value="">Made and received</option>@foreach (PhoneCall::DIRECTIONS as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach</select>
            <label for="cl-outcome" class="sr-only">Outcome</label>
            <select id="cl-outcome" wire:model.live="outcome" class="input w-full sm:w-36"><option value="">Any outcome</option>@foreach (PhoneCall::OUTCOMES as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach</select>
            <label for="cl-from" class="sr-only">From</label>
            <input id="cl-from" type="date" wire:model.live="from" class="input w-full sm:w-40">
            <label for="cl-to" class="sr-only">To</label>
            <input id="cl-to" type="date" wire:model.live="to" class="input w-full sm:w-40">
            </x-filters>
        </div>
        <div class="table-wrap">
            <table class="data-table">
                <thead><tr><th>When</th><th>Who</th><th>Call</th><th>Number</th><th>Lead</th><th class="text-right">Talk</th><th>Kept</th></tr></thead>
                <tbody>
                    @forelse ($calls as $c)
                        <tr wire:key="call-{{ $c->id }}">
                            <td class="whitespace-nowrap"><a href="{{ route('calls.show', $c) }}" wire:navigate class="font-medium text-brand-700 hover:underline">{{ Format::dateTime($c->started_at) }}</a></td>
                            <td>{{ $c->user?->name }}</td>
                            <td><span class="badge {{ $tone[$c->outcome] ?? '' }}">{{ $c->label() }}</span>@if ($c->channel !== 'sim')<span class="block text-xs text-slate-500">{{ PhoneCall::CHANNELS[$c->channel] ?? $c->channel }}</span>@endif</td>
                            <td class="whitespace-nowrap tabular-nums">{{ PhoneNumber::display($c->phone) }}</td>
                            <td>@if ($c->lead !== null && isset($openable[$c->lead->id]))<a href="{{ route('crm.leads.show', $c->lead) }}" wire:navigate class="text-brand-700 hover:underline">{{ $c->lead->name }}</a>@elseif ($c->lead !== null)<span class="text-slate-500">A lead</span>@else<span class="text-slate-400">—</span>@endif</td>
                            <td class="text-right tabular-nums">{{ PhoneCall::talk($c->duration_seconds) }}</td>
                            <td class="whitespace-nowrap text-xs text-slate-600">
                                @if ($c->hasRecording())<span title="A recording is kept">Recording</span>@endif
                                @if ($c->review !== null)<span class="ml-1" title="Reviewed">Score {{ $c->review->score === null ? '—' : rtrim(rtrim((string) $c->review->score, '0'), '.') }}</span>@endif
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="7" class="py-10 text-center text-slate-500">{{ $show === 'to_return' ? 'No missed calls are waiting to be called back.' : 'No calls match these filters.' }}</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if ($calls->hasPages())<div class="border-t border-slate-100 px-5 py-3">{{ $calls->links() }}</div>@endif
    </div>
</div>

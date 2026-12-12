@php
    use App\Modules\Calls\Models\PhoneCall;
    use App\Modules\Calls\Support\PhoneNumber;
    use App\Modules\Shared\Rules\IndianMobile;
    use App\Modules\Shared\Support\Format;

    $talk = fn (int $s) => PhoneCall::talk($s);
@endphp
<div class="space-y-6">
    <div class="flex flex-wrap items-end justify-between gap-3">
        <div class="max-w-3xl">
            <h1 class="text-2xl font-semibold text-slate-900">My calls</h1>
            <p class="mt-1 text-sm text-slate-500">Who to ring now: missed calls nobody has got through to, the calls planned for today, and new leads nobody has contacted yet. On a phone, <strong>Call</strong> dials the number; afterwards, log what happened.</p>
        </div>
        <div class="flex flex-wrap gap-2">
            <button type="button" class="btn-primary" wire:click="openLog" data-testid="log-a-call">Log a call</button>
            <a href="{{ route('calls.index') }}" wire:navigate class="btn-secondary">All my calls</a>
        </div>
    </div>

    @if ($notice !== '')<p class="rounded-md bg-emerald-50 px-4 py-2 text-sm text-emerald-800" data-testid="call-notice" aria-live="polite">{{ $notice }}</p>@endif

    @if ($logging)
        @include('calls.partials.log-form', ['idp' => 'mc'])
    @endif

    <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4" data-testid="my-call-stats">
        @include('analytics.partials.stat', ['key' => 'calls', 'label' => 'Calls today', 'value' => number_format($today['calls']), 'sub' => $today['outgoing'].' made · '.$today['incoming'].' received', 'tone' => 'blue'])
        @include('analytics.partials.stat', ['key' => 'connected', 'label' => 'Got through', 'value' => number_format($today['connected']), 'sub' => $today['not_answered'].' not answered or busy', 'tone' => 'green'])
        @include('analytics.partials.stat', ['key' => 'talk', 'label' => 'Talk time today', 'value' => $talk($today['talk_seconds']), 'sub' => $today['average_seconds'] === null ? 'No conversation yet' : 'Average '.$talk($today['average_seconds']).' a call', 'tone' => 'violet'])
        @include('analytics.partials.stat', ['key' => 'to_call_back', 'label' => 'To call back', 'value' => number_format($toReturn->count()), 'sub' => 'Missed in the last '.$windowDays.' '.\Illuminate\Support\Str::plural('day', $windowDays), 'tone' => $toReturn->isEmpty() ? 'slate' : 'rose'])
    </div>

    <section class="card" aria-labelledby="mc-missed" data-testid="call-back-list">
        <div class="card-header"><h2 id="mc-missed" class="text-sm font-semibold text-slate-900">Missed calls to call back <span class="font-normal text-slate-500">(nobody has got through to the number since)</span></h2></div>
        <div class="table-wrap">
            <table class="data-table">
                <thead><tr><th>From</th><th>Missed at</th><th>Lead</th><th class="text-right">Call back</th></tr></thead>
                <tbody>
                    @forelse ($toReturn as $c)
                        <tr wire:key="tr-{{ $c->id }}">
                            <td class="font-medium tabular-nums">{{ PhoneNumber::display($c->phone) }}</td>
                            <td>{{ Format::dateTime($c->started_at) }} <span class="text-xs text-slate-500">({{ strtolower(PhoneCall::OUTCOMES[$c->outcome]) }})</span></td>
                            <td>
                                @if ($c->lead !== null && isset($openable[$c->lead->id]))
                                    <a href="{{ route('crm.leads.show', $c->lead) }}" wire:navigate class="text-brand-700 hover:underline">{{ $c->lead->name }}</a>
                                @elseif ($c->lead === null && $canCreateLead && IndianMobile::normalise($c->phone) !== null)
                                    <a href="{{ route('crm.leads.create', ['mobile' => $c->phone]) }}" wire:navigate class="text-sm text-brand-700 hover:underline">Make a lead</a>
                                @else
                                    <span class="text-slate-400">—</span>
                                @endif
                            </td>
                            <td class="whitespace-nowrap text-right">
                                <a href="tel:{{ PhoneNumber::dial($c->phone) }}" class="btn-secondary btn-sm">Call</a>
                                <button type="button" class="btn-ghost btn-sm" wire:click="openLog('{{ $c->phone }}', {{ $c->lead_id ?? 'null' }})">Log</button>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="4" class="py-8 text-center text-slate-500">No missed calls waiting. Well done.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

    <div class="grid gap-5 lg:grid-cols-2">
        <section class="card" aria-labelledby="mc-due" data-testid="calls-due">
            <div class="card-header"><h2 id="mc-due" class="text-sm font-semibold text-slate-900">Calls planned for today <span class="font-normal text-slate-500">(and the late ones)</span></h2></div>
            <ul class="divide-y divide-slate-100">
                @forelse ($due as $f)
                    @php $lead = $f->subject; @endphp
                    <li wire:key="due-{{ $f->id }}" class="flex flex-wrap items-center justify-between gap-2 px-5 py-3">
                        <div class="min-w-0">
                            <a href="{{ route('crm.leads.show', $lead) }}" wire:navigate class="font-medium text-brand-700 hover:underline">{{ $lead->name }}</a>
                            <p class="text-xs {{ $f->scheduled_at->isPast() ? 'text-rose-700' : 'text-slate-500' }}">{{ $f->scheduled_at->isPast() ? 'Late — was due ' : 'Due ' }}{{ Format::dateTime($f->scheduled_at) }}{{ $lead->mobile ? ' · '.PhoneNumber::display($lead->mobile) : '' }}</p>
                        </div>
                        @if ($lead->mobile)
                            <div class="whitespace-nowrap">
                                <a href="tel:{{ PhoneNumber::dial($lead->mobile) }}" class="btn-secondary btn-sm">Call</a>
                                <button type="button" class="btn-ghost btn-sm" wire:click="openLog('{{ $lead->mobile }}', {{ $lead->id }})">Log</button>
                            </div>
                        @endif
                    </li>
                @empty
                    <li class="px-5 py-8 text-center text-sm text-slate-500">No calls planned for today.</li>
                @endforelse
            </ul>
        </section>

        <section class="card" aria-labelledby="mc-new" data-testid="new-leads">
            <div class="card-header"><h2 id="mc-new" class="text-sm font-semibold text-slate-900">New leads not yet contacted <span class="font-normal text-slate-500">(oldest first)</span></h2></div>
            <ul class="divide-y divide-slate-100">
                @forelse ($fresh as $lead)
                    <li wire:key="new-{{ $lead->id }}" class="flex flex-wrap items-center justify-between gap-2 px-5 py-3">
                        <div class="min-w-0">
                            <a href="{{ route('crm.leads.show', $lead->id) }}" wire:navigate class="font-medium text-brand-700 hover:underline">{{ $lead->name }}</a>
                            <p class="text-xs text-slate-500">{{ $lead->lead_number }}{{ $lead->city ? ' · '.$lead->city : '' }} · came in {{ $lead->created_at->diffForHumans() }}</p>
                        </div>
                        @if ($lead->mobile)
                            <div class="whitespace-nowrap">
                                <a href="tel:{{ PhoneNumber::dial($lead->mobile) }}" class="btn-secondary btn-sm">Call</a>
                                <button type="button" class="btn-ghost btn-sm" wire:click="openLog('{{ $lead->mobile }}', {{ $lead->id }})">Log</button>
                            </div>
                        @endif
                    </li>
                @empty
                    <li class="px-5 py-8 text-center text-sm text-slate-500">Every lead you have has been contacted.</li>
                @endforelse
            </ul>
        </section>
    </div>
</div>

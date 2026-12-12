@php
    use App\Modules\Calls\Models\PhoneCall;
    use App\Modules\Calls\Support\PhoneNumber;
    use App\Modules\Shared\Support\Format;
@endphp
<div>
    @if ($canLog || $canSee)
        <section class="card" aria-labelledby="s-calls" id="calls" data-testid="lead-calls">
            <div class="card-header flex-wrap gap-2">
                <h2 id="s-calls" class="text-sm font-semibold text-slate-900">Calls</h2>
                @if ($canLog)
                    <div class="flex flex-wrap gap-2">
                        @if ($lead->mobile)<a href="tel:{{ PhoneNumber::dial($lead->mobile) }}" class="btn-secondary btn-sm">Call {{ PhoneNumber::display($lead->mobile) }}</a>@endif
                        <button type="button" class="btn-ghost btn-sm" wire:click="logForLead" data-testid="lead-log-call">Log a call</button>
                    </div>
                @endif
            </div>
            <div class="card-body space-y-3">
                @if ($notice !== '')<p class="rounded-md bg-emerald-50 px-3 py-2 text-sm text-emerald-800" aria-live="polite" data-testid="lead-call-notice">{{ $notice }}</p>@endif
                @if ($logging)
                    @include('calls.partials.log-form', ['idp' => 'lp'])
                @endif
                @if ($canSee)
                    @if ($calls->isEmpty())
                        <p class="text-sm text-slate-500">No calls with this lead yet.</p>
                    @else
                        <ul class="divide-y divide-slate-100 text-sm">
                            @foreach ($calls as $c)
                                <li wire:key="lc-{{ $c->id }}" class="flex flex-wrap items-center justify-between gap-2 py-2">
                                    <a href="{{ route('calls.show', $c) }}" wire:navigate class="text-brand-700 hover:underline">{{ Format::dateTime($c->started_at) }}</a>
                                    <span>{{ $c->label() }}</span>
                                    <span class="tabular-nums text-slate-600">{{ PhoneCall::talk($c->duration_seconds) }}</span>
                                    <span class="text-slate-500">{{ $c->user?->name }}</span>
                                </li>
                            @endforeach
                        </ul>
                    @endif
                @endif
            </div>
        </section>
    @endif
</div>

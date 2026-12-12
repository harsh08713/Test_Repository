@php
    use App\Modules\Calls\Models\PhoneCall;
    use App\Modules\Shared\Support\Format;

    $talk = fn (int $s) => PhoneCall::talk($s);
    $most = max(1, ...array_map(fn ($r) => $r['talk_seconds'], $rows ?: [['talk_seconds' => 1]]));
    // only the hours that had calls, and the working day around them, so the chart is not mostly empty night
    $busy = array_keys(array_filter(array_map(fn ($o, $i) => $o + $i, $hours['outgoing'], $hours['incoming'])));
    $first = $busy === [] ? 9 : min(9, min($busy));
    $last = $busy === [] ? 19 : max(19, max($busy));
    $slice = fn (array $values) => array_slice($values, $first, $last - $first + 1);
@endphp
<div class="space-y-6">
    <div class="flex flex-wrap items-end justify-between gap-3">
        <div class="max-w-3xl">
            <h1 class="text-2xl font-semibold text-slate-900">Call dashboard</h1>
            <p class="mt-1 text-sm text-slate-500">Calls made and received by you and the people you manage: how many got through, the talk time, what was missed and is still to call back, and how the reviewed calls scored.</p>
        </div>
        <div class="flex flex-wrap items-end gap-3">
            <div>
                <label for="cd-period" class="block text-xs text-slate-500">Period</label>
                <select id="cd-period" wire:model.live="period" class="input w-40">@foreach ($periods as $key => $name)<option value="{{ $key }}">{{ $name }}</option>@endforeach</select>
            </div>
            @if (count($teamOptions) > 0)
                <div>
                    <label for="cd-team" class="block text-xs text-slate-500">Team</label>
                    <select id="cd-team" wire:model.live="team" class="input w-44"><option value="">All</option>@foreach ($teamOptions as $id => $name)<option value="{{ $id }}">{{ $name }}</option>@endforeach</select>
                </div>
            @endif
            @if (count($people) > 1)
                <div>
                    <label for="cd-person" class="block text-xs text-slate-500">Person</label>
                    <select id="cd-person" wire:model.live="person" class="input w-44"><option value="">Everyone</option>@foreach ($people as $id => $name)<option value="{{ $id }}">{{ $name }}</option>@endforeach</select>
                </div>
            @endif
        </div>
    </div>

    <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3" data-testid="call-cards">
        @include('analytics.partials.stat', ['key' => 'calls', 'label' => 'Calls — '.strtolower($label), 'value' => number_format($totals['calls']), 'sub' => $totals['outgoing'].' made · '.$totals['incoming'].' received · '.$totals['numbers'].' numbers', 'tone' => 'blue', 'url' => route('calls.index')])
        @include('analytics.partials.stat', ['key' => 'connected', 'label' => 'Got through', 'value' => number_format($totals['connected']), 'sub' => $totals['not_answered'].' made calls not answered or busy', 'tone' => 'green'])
        @include('analytics.partials.stat', ['key' => 'talk', 'label' => 'Talk time', 'value' => $talk($totals['talk_seconds']), 'sub' => $totals['average_seconds'] === null ? 'No conversation in the period' : 'Average call '.$talk($totals['average_seconds']), 'tone' => 'violet'])
        @include('analytics.partials.stat', ['key' => 'missed', 'label' => 'Missed', 'value' => number_format($totals['missed']), 'sub' => 'Received calls missed or rejected in the period', 'tone' => 'amber'])
        @include('analytics.partials.stat', ['key' => 'to_call_back', 'label' => 'Still to call back', 'value' => number_format($toCallBack), 'sub' => 'Missed in the last '.$windowDays.' days, not got through to since', 'tone' => $toCallBack > 0 ? 'rose' : 'slate', 'url' => route('calls.index', ['show' => 'to_return'])])
        @include('analytics.partials.stat', ['key' => 'quality', 'label' => 'Average review score', 'value' => $quality['average'] ?? '—', 'sub' => $quality['reviews'].' '.\Illuminate\Support\Str::plural('call', $quality['reviews']).' reviewed in the period', 'tone' => 'slate'])
    </div>

    <section class="card" aria-labelledby="cd-people" data-testid="call-people">
        <div class="card-header"><h2 id="cd-people" class="text-sm font-semibold text-slate-900">By person <span class="font-normal text-slate-500">(the most talk time first)</span></h2></div>
        <div class="table-wrap">
            <table class="data-table">
                <thead><tr><th>Person</th><th class="w-1/4">Talk time</th><th class="text-right">Calls</th><th class="text-right">Made</th><th class="text-right">Received</th><th class="text-right">Got through</th><th class="text-right">Missed</th><th class="text-right">Avg call</th><th class="text-right">Between calls</th><th class="text-right">To call back</th></tr></thead>
                <tbody>
                    @forelse ($rows as $r)
                        <tr wire:key="cp-{{ $r['user_id'] }}" data-person="{{ $r['user_id'] }}">
                            <td class="whitespace-nowrap font-medium">{{ $r['name'] }}<span class="block text-xs font-normal text-slate-500">{{ $r['first_call'] ? 'First '.Format::dateTime($r['first_call']) : '' }}</span></td>
                            <td>
                                <div class="flex items-center gap-2">
                                    <div class="h-2 flex-1 rounded-full bg-slate-100" aria-hidden="true"><div class="h-2 rounded-full bg-slate-700" style="width: {{ round($r['talk_seconds'] / $most * 100) }}%"></div></div>
                                    <span class="w-16 text-right tabular-nums" data-talk>{{ $talk($r['talk_seconds']) }}</span>
                                </div>
                            </td>
                            <td class="text-right tabular-nums">{{ $r['calls'] }}</td>
                            <td class="text-right tabular-nums">{{ $r['outgoing'] }}</td>
                            <td class="text-right tabular-nums">{{ $r['incoming'] }}</td>
                            <td class="text-right tabular-nums">{{ $r['connected'] }}</td>
                            <td class="text-right tabular-nums">{{ $r['missed'] }}</td>
                            <td class="text-right tabular-nums">{{ $r['average_seconds'] === null ? '—' : $talk($r['average_seconds']) }}</td>
                            <td class="text-right tabular-nums" title="From the first call of each day to the end of the last, less the talk time">{{ $talk($r['between_seconds']) }}</td>
                            <td class="text-right tabular-nums {{ $r['to_call_back'] > 0 ? 'font-semibold text-rose-700' : '' }}">{{ $r['to_call_back'] }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="10" class="py-10 text-center text-slate-500">No calls in this period.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <p class="border-t border-slate-100 px-5 py-2 text-xs text-slate-500">“Between calls” runs from the start of each day’s first call to the end of its last, less the talk time: time spent on other work counts in it, so it says how a calling day went, not whether somebody was working.</p>
    </section>

    <div class="grid gap-5 lg:grid-cols-2">
        <section class="card" aria-labelledby="cd-hours">
            <div class="card-header"><h2 id="cd-hours" class="text-sm font-semibold text-slate-900">Calls by hour of the day</h2></div>
            <div class="card-body">
                @if ($totals['calls'] === 0)
                    <p class="text-sm text-slate-500">No calls in this period.</p>
                @else
                    @include('analytics.partials.chart', ['spec' => ['kind' => 'trend', 'money' => false, 'integer' => true, 'labels' => $slice($hours['labels']), 'series' => [
                        ['type' => 'bar', 'label' => 'Made', 'data' => $slice($hours['outgoing']), 'color' => '#0ea5e9'],
                        ['type' => 'bar', 'label' => 'Received', 'data' => $slice($hours['incoming']), 'color' => '#8b5cf6'],
                    ]], 'height' => 'h-64', 'label' => 'Calls made and received in each hour of the day'])
                @endif
            </div>
        </section>

        <section class="card" aria-labelledby="cd-quality" data-testid="call-quality">
            <div class="card-header"><h2 id="cd-quality" class="text-sm font-semibold text-slate-900">Where calls need to improve <span class="font-normal text-slate-500">(reviewed calls, the weakest check first)</span></h2></div>
            <div class="card-body space-y-4 text-sm">
                @if ($quality['reviews'] === 0)
                    <p class="text-slate-500">No calls of this period have been reviewed. A manager reviews a call from its page against the company’s call checklist.</p>
                @else
                    <table class="data-table">
                        <thead><tr><th>Check</th><th class="text-right">Calls rated</th><th class="text-right">Done</th></tr></thead>
                        <tbody>
                            @foreach ($quality['checks'] as $check)
                                <tr wire:key="qc-{{ md5($check['name']) }}"><td>{{ $check['name'] }}</td><td class="text-right tabular-nums">{{ $check['rated'] }}</td><td class="text-right tabular-nums">{{ $check['done_percent'] === null ? '—' : $check['done_percent'].' %' }}</td></tr>
                            @endforeach
                        </tbody>
                    </table>
                    <table class="data-table">
                        <thead><tr><th>Person</th><th class="text-right">Reviews</th><th class="text-right">Average score</th></tr></thead>
                        <tbody>
                            @foreach ($quality['people'] as $p)
                                <tr wire:key="qp-{{ $p['user_id'] }}"><td>{{ $p['name'] }}</td><td class="text-right tabular-nums">{{ $p['reviews'] }}</td><td class="text-right tabular-nums">{{ $p['average'] ?? '—' }}</td></tr>
                            @endforeach
                        </tbody>
                    </table>
                @endif
            </div>
        </section>
    </div>
</div>

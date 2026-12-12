@php
    $statuses = [
        'active' => ['Active', 'bg-emerald-100 text-emerald-800'],
        'viewing' => ['Signed in, no changes', 'bg-sky-100 text-sky-800'],
        'dormant' => ['Dormant', 'bg-amber-100 text-amber-800'],
        'never' => ['Never signed in', 'bg-rose-100 text-rose-800'],
        'switched_off' => ['Switched off', 'bg-slate-100 text-slate-600'],
    ];
    $when = fn ($iso) => $iso ? \Illuminate\Support\Carbon::parse($iso)->format('d-m-Y H:i') : '—';
    $max = max(1, collect($report['daily'])->max('actions'));
@endphp
<div class="space-y-5">
    <div class="flex flex-wrap items-center justify-between gap-3">
        <div class="max-w-3xl">
            <h1 class="text-2xl font-semibold text-slate-900">User activity</h1>
            <p class="mt-1 text-sm text-slate-500">Who is using the system. A <em>change</em> is anything the audit log recorded (created, updated, approved…), so someone who only looks at screens shows as “signed in, no changes”. The people are the members of this company.</p>
        </div>
        <div>
            <label for="ua-days" class="sr-only">Period</label>
            <select id="ua-days" wire:model.live="days" class="input w-44">
                @foreach ($periods as $p)<option value="{{ $p }}">Last {{ $p }} days</option>@endforeach
            </select>
        </div>
    </div>

    <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-5">
        <div class="card card-body"><p class="text-xs text-slate-500">People</p><p class="mt-1 text-2xl font-semibold tabular-nums text-slate-900">{{ $report['summary']['members'] }}</p></div>
        <div class="card card-body"><p class="text-xs text-slate-500">Made changes</p><p class="mt-1 text-2xl font-semibold tabular-nums text-emerald-700">{{ $report['summary']['active'] }}</p></div>
        <div class="card card-body"><p class="text-xs text-slate-500">Signed in</p><p class="mt-1 text-2xl font-semibold tabular-nums text-slate-900">{{ $report['summary']['signed_in'] }}</p></div>
        <div class="card card-body"><p class="text-xs text-slate-500">Dormant</p><p class="mt-1 text-2xl font-semibold tabular-nums {{ $report['summary']['dormant'] > 0 ? 'text-amber-700' : 'text-slate-900' }}">{{ $report['summary']['dormant'] }}</p><p class="mt-1 text-xs text-slate-500">no sign-in this period, no changes</p></div>
        <div class="card card-body"><p class="text-xs text-slate-500">Never signed in</p><p class="mt-1 text-2xl font-semibold tabular-nums {{ $report['summary']['never'] > 0 ? 'text-rose-700' : 'text-slate-900' }}">{{ $report['summary']['never'] }}</p></div>
    </div>

    <section class="card" aria-labelledby="ua-daily">
        <div class="card-header"><h2 id="ua-daily" class="text-sm font-semibold text-slate-900">Changes per day</h2><span class="text-xs text-slate-500">{{ number_format($report['summary']['actions']) }} in all</span></div>
        <div class="card-body">
            <div class="flex h-24 items-end gap-px" role="img" aria-label="Changes per day over the last {{ $report['days'] }} days">
                @foreach ($report['daily'] as $d)
                    <div class="min-w-px flex-1 rounded-t bg-brand-500/80" style="height: {{ $d['actions'] === 0 ? 2 : max(4, (int) round($d['actions'] / $max * 100)) }}%" title="{{ \Illuminate\Support\Carbon::parse($d['date'])->format('d-m-Y') }}: {{ $d['actions'] }}"></div>
                @endforeach
            </div>
            <div class="mt-1 flex justify-between text-xs text-slate-500"><span>{{ \Illuminate\Support\Carbon::parse($report['since'])->format('d-m-Y') }}</span><span>today</span></div>
        </div>
    </section>

    <div class="grid gap-5 lg:grid-cols-3">
        <section class="card lg:col-span-2" aria-labelledby="ua-people">
            <div class="card-header"><h2 id="ua-people" class="text-sm font-semibold text-slate-900">People, most active first</h2></div>
            <div class="table-wrap">
                <table class="data-table">
                    <thead><tr><th>Person</th><th>Status</th><th>Last sign-in</th><th class="text-right">Changes</th><th class="text-right">Created</th><th class="text-right">Updated</th><th>Mostly works on</th><th>Last change</th></tr></thead>
                    <tbody>
                        @forelse ($report['people'] as $p)
                            <tr wire:key="ua-{{ $p['id'] }}">
                                <td><span class="font-medium text-slate-900">{{ $p['name'] }}</span><span class="block text-xs text-slate-500">{{ $p['email'] }}</span></td>
                                <td><span class="badge {{ $statuses[$p['status']][1] }}">{{ $statuses[$p['status']][0] }}</span></td>
                                <td class="tabular-nums">{{ $when($p['last_login_at']) }}@if ($p['days_since_login'] !== null && $p['days_since_login'] >= $dormantDays)<span class="block text-xs text-amber-700">{{ $p['days_since_login'] }} days ago</span>@endif</td>
                                <td class="text-right font-semibold tabular-nums">{{ $p['actions'] }}</td>
                                <td class="text-right tabular-nums">{{ $p['created'] }}</td>
                                <td class="text-right tabular-nums">{{ $p['updated'] }}</td>
                                <td>{{ $p['busiest'] ?? '—' }}</td>
                                <td class="tabular-nums">{{ $when($p['last_action_at']) }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="8" class="py-10 text-center text-slate-500">There are no people in this company yet.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>

        <section class="card" aria-labelledby="ua-areas">
            <div class="card-header"><h2 id="ua-areas" class="text-sm font-semibold text-slate-900">Where the changes were</h2></div>
            <ul class="divide-y divide-slate-100 text-sm">
                @forelse ($report['areas'] as $a)
                    <li class="flex justify-between gap-3 px-5 py-2" wire:key="ua-area-{{ $loop->index }}"><span class="text-slate-800">{{ $a['area'] }}</span><span class="tabular-nums text-slate-600">{{ number_format($a['actions']) }}</span></li>
                @empty
                    <li class="px-5 py-6 text-center text-slate-500">No changes recorded in this period.</li>
                @endforelse
            </ul>
        </section>
    </div>
</div>

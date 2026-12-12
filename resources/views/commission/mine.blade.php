@php
    use App\Modules\Shared\Support\Format;
@endphp
<div class="mx-auto max-w-5xl space-y-5">
    <div class="flex flex-wrap items-start justify-between gap-3">
        <div class="max-w-3xl">
            <h1 class="text-2xl font-semibold text-slate-900">My commission</h1>
            <p class="mt-1 text-sm text-slate-500">Your share of each approved commission run: commission on the taxable value of your invoices (without GST), less returns where the scheme says so. When a period is calculated again after approval, the new run pays only the difference.</p>
        </div>
        <div class="flex flex-wrap gap-2">
            <a href="{{ route('commission.plans') }}" wire:navigate class="btn-secondary">Schemes</a>
            @if ($seesAll)<a href="{{ route('commission.runs.index') }}" wire:navigate class="btn-secondary">All runs</a>@endif
        </div>
    </div>

    <div class="card">
        <div class="table-wrap">
            <table class="data-table">
                <thead><tr><th>Run</th><th>Period</th><th class="text-right">Sales counted</th><th class="text-right">Commission</th><th class="text-right">Paid before</th><th class="text-right">This run pays</th><th></th></tr></thead>
                <tbody>
                    @forelse ($statements as $s)
                        <tr wire:key="my-{{ $s['run']->id }}">
                            <td><span class="font-mono text-xs">{{ $s['run']->run_number }}</span><span class="block text-xs text-slate-500">{{ $s['run']->plan?->name }}</span></td>
                            <td class="tabular-nums">{{ Format::date($s['run']->period_from) }} – {{ Format::date($s['run']->period_to) }}</td>
                            <td class="text-right tabular-nums">₹ {{ Format::number($s['share']['base'], 2) }}</td>
                            <td class="text-right tabular-nums">₹ {{ Format::number($s['share']['commission'], 2) }}</td>
                            <td class="text-right tabular-nums text-slate-500">₹ {{ Format::number($s['share']['before'], 2) }}</td>
                            <td @class(['text-right tabular-nums font-semibold', 'text-rose-700' => bccomp($s['share']['payable'], '0', 2) < 0])>₹ {{ Format::number($s['share']['payable'], 2) }}</td>
                            <td><button type="button" wire:click="toggleRun({{ $s['run']->id }})" class="text-xs font-medium text-brand-700 hover:underline">{{ $openRun === $s['run']->id ? 'Hide' : 'Lines' }}</button></td>
                        </tr>
                        @if ($openRun === $s['run']->id)
                            <tr wire:key="my-lines-{{ $s['run']->id }}">
                                <td colspan="7" class="bg-slate-50">
                                    <ul class="divide-y divide-slate-100 text-xs">
                                        @forelse ($lines as $l)
                                            <li class="flex flex-wrap justify-between gap-2 py-1"><span>{{ Format::date($l->document_date) }} · <span class="font-mono">{{ $l->document_number }}</span> · {{ $l->item_name }}{{ $l->source === 'return' ? ' (returned)' : '' }}</span><span class="tabular-nums">₹ {{ Format::number($l->base, 2) }} × {{ rtrim(rtrim((string) $l->rate_percent, '0'), '.') }} % = ₹ {{ Format::number($l->commission, 2) }}</span></li>
                                        @empty
                                            <li class="py-1 text-slate-500">No line of yours in this run (an adjustment that took back an earlier payment).</li>
                                        @endforelse
                                    </ul>
                                </td>
                            </tr>
                        @endif
                    @empty
                        <tr><td colspan="7" class="py-10 text-center text-slate-500">No approved commission for you yet.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
</div>

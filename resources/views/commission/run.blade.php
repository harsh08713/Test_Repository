@php
    use App\Modules\Shared\Support\Format;

    $pct = fn ($v) => rtrim(rtrim((string) $v, '0'), '.');
@endphp
<div class="mx-auto max-w-5xl space-y-5">
    <div class="flex flex-wrap items-start justify-between gap-3">
        <div class="min-w-0">
            <p class="text-sm text-slate-500"><a href="{{ route('commission.runs.index') }}" wire:navigate class="hover:text-brand-700">Commission runs</a></p>
            <h1 class="mt-1 text-2xl font-semibold text-slate-900">{{ $run->plan?->name }} <span class="font-mono text-base font-normal text-slate-500">{{ $run->run_number }}</span></h1>
            <p class="mt-1 text-sm text-slate-600">{{ Format::date($run->period_from) }} – {{ Format::date($run->period_to) }} · rates of version {{ $run->planVersion?->version }} · calculated {{ Format::dateTime($run->calculated_at) }} by {{ $run->calculator?->name ?? 'a former user' }}</p>
        </div>
    </div>

    <x-status />
    @unless ($run->isCurrent())<div class="rounded-lg border border-slate-200 bg-slate-50 px-3 py-2 text-sm text-slate-700">This run was replaced by a newer calculation of the same period and is kept for the record.</div>@endunless

    <section class="card" aria-labelledby="run-totals">
        <div class="card-header"><h2 id="run-totals" class="text-sm font-semibold text-slate-900">Totals</h2></div>
        <dl class="card-body grid gap-4 sm:grid-cols-4">
            <div><dt class="text-xs text-slate-500">Sales counted (taxable, less returns)</dt><dd class="text-lg font-semibold tabular-nums text-slate-900">₹ {{ Format::number($run->base_amount, 2) }}</dd></div>
            <div><dt class="text-xs text-slate-500">Commission for the period</dt><dd class="text-lg font-semibold tabular-nums text-slate-900">₹ {{ Format::number($run->commission_amount, 2) }}</dd></div>
            <div><dt class="text-xs text-slate-500">Already approved before</dt><dd class="text-lg font-semibold tabular-nums text-slate-900">₹ {{ Format::number($run->already_approved, 2) }}</dd></div>
            <div><dt class="text-xs text-slate-500">This run pays</dt><dd @class(['text-lg font-semibold tabular-nums', 'text-rose-700' => bccomp((string) $run->payable_amount, '0', 2) < 0, 'text-slate-900' => bccomp((string) $run->payable_amount, '0', 2) >= 0])>₹ {{ Format::number($run->payable_amount, 2) }}</dd></div>
        </dl>
    </section>

    <section class="card" aria-labelledby="run-people">
        <div class="card-header"><h2 id="run-people" class="text-sm font-semibold text-slate-900">By salesperson</h2></div>
        <div class="table-wrap">
            <table class="data-table">
                <thead><tr><th>Salesperson</th><th class="text-right">Sales counted</th><th class="text-right">Commission</th><th class="text-right">Approved before</th><th class="text-right">This run pays</th></tr></thead>
                <tbody>
                    @forelse ($shares as $s)
                        <tr wire:key="sh-{{ $s['user_id'] }}">
                            <td>{{ $names[$s['user_id']] ?? 'A former user' }}</td>
                            <td class="text-right tabular-nums">₹ {{ Format::number($s['base'], 2) }}</td>
                            <td class="text-right tabular-nums">₹ {{ Format::number($s['commission'], 2) }}</td>
                            <td class="text-right tabular-nums text-slate-500">₹ {{ Format::number($s['before'], 2) }}</td>
                            <td @class(['text-right tabular-nums font-semibold', 'text-rose-700' => bccomp($s['payable'], '0', 2) < 0])>₹ {{ Format::number($s['payable'], 2) }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="5" class="py-6 text-center text-slate-500">No invoice in the period was credited to a salesperson.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

    <section class="card" aria-labelledby="run-lines">
        <div class="card-header flex-wrap gap-2">
            <h2 id="run-lines" class="text-sm font-semibold text-slate-900">Lines <span class="font-normal text-slate-500">({{ number_format($lineCount) }}{{ $lineCount > 300 ? ', the first 300 shown' : '' }})</span></h2>
            <label for="run-person" class="sr-only">Salesperson</label>
            <select id="run-person" wire:model.live="person" class="input w-full sm:w-56"><option value="">Everyone</option>@foreach ($names as $id => $name)<option value="{{ $id }}">{{ $name }}</option>@endforeach</select>
        </div>
        <div class="table-wrap">
            <table class="data-table">
                <thead><tr><th>Date</th><th>Document</th><th>Salesperson</th><th>Item</th><th class="text-right">Taxable</th><th class="text-right">Rate</th><th class="text-right">Commission</th></tr></thead>
                <tbody>
                    @foreach ($lines as $l)
                        <tr wire:key="ln-{{ $l->id }}">
                            <td class="tabular-nums">{{ Format::date($l->document_date) }}</td>
                            <td class="font-mono text-xs">{{ $l->document_number }}{{ $l->source === 'return' ? ' (return)' : '' }}</td>
                            <td>{{ $names[$l->user_id] ?? 'A former user' }}</td>
                            <td>{{ $l->item_name }}</td>
                            <td class="text-right tabular-nums">₹ {{ Format::number($l->base, 2) }}</td>
                            <td class="text-right tabular-nums">{{ $pct($l->rate_percent) }} %</td>
                            <td class="text-right tabular-nums">₹ {{ Format::number($l->commission, 2) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </section>

    @if ($run->isCurrent())
        <livewire:shared.approval-panel type="commission_run" :id="$run->id" :key="'ap-'.$run->id" />
    @endif
</div>

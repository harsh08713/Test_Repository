@php
    use App\Modules\Shared\Support\Format;

    $qty = fn ($v) => $v === null ? '' : (rtrim(rtrim((string) $v, '0'), '.') ?: '0');
@endphp
<div class="space-y-5">
    <div>
        <p class="text-sm text-slate-500"><a href="{{ route('job-work.index') }}" wire:navigate class="hover:text-brand-700">Job work</a></p>
        <h1 class="mt-1 text-2xl font-semibold text-slate-900">ITC-04 working</h1>
        <p class="mt-1 max-w-3xl text-sm text-slate-500">What was sent to job workers and what came back, laid out as the tables of GST form ITC-04 (rule 45(3)). It is the working for the form — make the upload file with the GST offline tool. A principal with a turnover above ₹5 crore files half-yearly (by 25 October and 25 April); others yearly (by 25 April).</p>
    </div>

    <div class="card">
        <div class="card-body flex flex-wrap items-end gap-3">
            <div>
                <label for="itc-period" class="label">Period</label>
                <select id="itc-period" wire:model.live="period" class="input w-full sm:w-64">
                    <option value="">Dates of my choice</option>
                    @foreach ($periods as $key => $p)<option value="{{ $key }}">{{ $p['label'] }}</option>@endforeach
                </select>
            </div>
            <div><label for="itc-from" class="label">From</label><input id="itc-from" type="date" wire:model.live.debounce.600ms="from" class="input"></div>
            <div><label for="itc-to" class="label">To</label><input id="itc-to" type="date" wire:model.live.debounce.600ms="to" class="input"></div>
            <div>
                <label for="itc-branch" class="label">Branch</label>
                <select id="itc-branch" wire:model.live="branch" class="input w-full sm:w-48">
                    <option value="">Every branch I work in</option>
                    @foreach ($branchOptions as $id => $name)<option value="{{ $id }}">{{ $name }}</option>@endforeach
                </select>
            </div>
            @if ($canReport && $statement !== null)
                <div class="flex flex-wrap gap-2">
                    <a href="{{ route('reports.run', ['key' => 'itc04-goods-sent', ...$reportQuery]) }}" wire:navigate class="btn-secondary">Table 4 report</a>
                    <a href="{{ route('reports.run', ['key' => 'itc04-goods-received', ...$reportQuery]) }}" wire:navigate class="btn-secondary">Table 5A report</a>
                </div>
            @endif
        </div>
        @if ($dateProblem)<p class="error px-5 pb-4" role="alert">{{ $dateProblem }}</p>@endif
    </div>

    @if ($statement !== null)
        <div class="grid gap-4 sm:grid-cols-4">
            <div class="card p-4"><span class="block text-xs uppercase text-slate-500">Challan lines sent</span><span class="mt-1 block text-2xl font-semibold text-slate-900" id="itc-sent-lines">{{ $statement['totals']['sent_lines'] }}</span></div>
            <div class="card p-4"><span class="block text-xs uppercase text-slate-500">Value sent</span><span class="mt-1 block text-2xl font-semibold text-slate-900">{{ Format::inr($statement['totals']['sent_value']) }}</span></div>
            <div class="card p-4"><span class="block text-xs uppercase text-slate-500">Lines received back</span><span class="mt-1 block text-2xl font-semibold text-slate-900" id="itc-received-lines">{{ $statement['totals']['received_lines'] }}</span></div>
            <div class="card p-4"><span class="block text-xs uppercase text-slate-500">Out past the time allowed</span><span @class(['mt-1 block text-2xl font-semibold', 'text-rose-700' => bccomp($statement['totals']['overdue_value'], '0', 2) > 0, 'text-slate-900' => bccomp($statement['totals']['overdue_value'], '0', 2) === 0])>{{ Format::inr($statement['totals']['overdue_value']) }}</span></div>
        </div>

        @if ($statement['problems'] !== [])
            <section class="rounded-md border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900" aria-labelledby="itc-problems">
                <h2 id="itc-problems" class="font-semibold">To put right before filing</h2>
                <ul class="mt-1 list-disc space-y-1 pl-5">@foreach ($statement['problems'] as $p)<li>{{ $p }}</li>@endforeach</ul>
            </section>
        @endif

        <section class="card" aria-labelledby="itc-t4">
            <div class="card-header"><h2 id="itc-t4" class="text-sm font-semibold text-slate-900">Table 4 — inputs sent for job work</h2><span class="text-xs text-slate-500">No tax is paid on them (section 143); the rates are what would apply</span></div>
            <div class="table-wrap">
                <table class="min-w-full text-sm">
                    <thead class="bg-slate-50 text-left text-xs uppercase text-slate-500">
                        <tr><th class="px-3 py-2">Job worker</th><th class="px-3 py-2">Challan</th><th class="px-3 py-2">Goods</th><th class="px-3 py-2">HSN</th><th class="px-3 py-2 text-right">Quantity</th><th class="px-3 py-2 text-right">Taxable value</th><th class="px-3 py-2">Rates %</th></tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        @forelse ($statement['sent'] as $i => $r)
                            <tr wire:key="t4-{{ $i }}">
                                <td class="px-3 py-2">{{ $r['worker'] }}<span class="block text-xs text-slate-500">{{ $r['worker_gstin'] ?? ($r['worker_state'] ? 'Unregistered · '.$r['worker_state'] : 'No GSTIN or state') }}</span></td>
                                <td class="px-3 py-2"><span class="font-mono text-xs">{{ $r['challan_no'] }}</span><span class="block text-xs text-slate-500">{{ Format::date($r['challan_date']) }}</span></td>
                                <td class="px-3 py-2">{{ $r['item_name'] }}<span class="block text-xs text-slate-500">{{ $r['goods_type'] }}</span></td>
                                <td class="px-3 py-2">{{ $r['hsn'] ?? '—' }}</td>
                                <td class="px-3 py-2 text-right">{{ $qty($r['quantity']) }} {{ $r['uqc'] }}</td>
                                <td class="px-3 py-2 text-right">{{ Format::number($r['taxable_value']) }}</td>
                                <td class="px-3 py-2 text-xs">{{ $r['igst_rate'] !== null ? 'IGST '.$r['igst_rate'] : ($r['cgst_rate'] !== null ? 'CGST '.$r['cgst_rate'].' + SGST '.$r['sgst_rate'] : '—') }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="7" class="px-3 py-6 text-center text-slate-500">Nothing was sent for job work in this period.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>

        <section class="card" aria-labelledby="itc-t5">
            <div class="card-header"><h2 id="itc-t5" class="text-sm font-semibold text-slate-900">Table 5A — inputs received back</h2><span class="text-xs text-slate-500">Against the original challan, oldest material first</span></div>
            <div class="table-wrap">
                <table class="min-w-full text-sm">
                    <thead class="bg-slate-50 text-left text-xs uppercase text-slate-500">
                        <tr><th class="px-3 py-2">Job worker</th><th class="px-3 py-2">Received</th><th class="px-3 py-2">Goods</th><th class="px-3 py-2 text-right">Quantity</th><th class="px-3 py-2">Original challan</th><th class="px-3 py-2">Nature of work</th><th class="px-3 py-2 text-right">Losses</th></tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        @forelse ($statement['received'] as $i => $r)
                            <tr wire:key="t5-{{ $i }}">
                                <td class="px-3 py-2">{{ $r['worker'] }}<span class="block text-xs text-slate-500">{{ $r['worker_gstin'] ?? $r['worker_state'] ?? '' }}</span></td>
                                <td class="px-3 py-2">{{ Format::date($r['received_date']) }}<span class="block text-xs text-slate-500">{{ $r['worker_document_no'] ? 'Their challan '.$r['worker_document_no'] : 'No document of theirs' }}</span></td>
                                <td class="px-3 py-2">{{ $r['item_name'] }}<span class="block text-xs text-slate-500">{{ $r['received_as'] }}</span></td>
                                <td class="px-3 py-2 text-right">{{ $qty($r['quantity']) }} {{ $r['uqc'] }}</td>
                                <td class="px-3 py-2"><span class="font-mono text-xs">{{ $r['original_challan_no'] ?? '—' }}</span><span class="block text-xs text-slate-500">{{ $r['original_challan_date'] ? Format::date($r['original_challan_date']) : '' }}</span></td>
                                <td class="px-3 py-2">{{ $r['nature'] }}</td>
                                <td class="px-3 py-2 text-right">{{ $r['loss_quantity'] !== null ? $qty($r['loss_quantity']).' '.$r['loss_uqc'] : '—' }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="7" class="px-3 py-6 text-center text-slate-500">Nothing came back from job work in this period.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            <p class="border-t border-slate-100 px-5 py-2 text-xs text-slate-500">Tables 5B (sent on from one job worker to another) and 5C (sold from the job worker’s premises) are empty: the system does not record either.</p>
        </section>

        @if ($statement['overdue'] !== [])
            <section class="card border-rose-200" aria-labelledby="itc-over">
                <div class="card-header"><h2 id="itc-over" class="text-sm font-semibold text-rose-800">Still out past the time allowed</h2><span class="text-xs text-slate-500">GST treats these inputs as supplied to the job worker on the day the time ran out (section 143(3)): tax is due on them</span></div>
                <ul class="divide-y divide-slate-100 text-sm">
                    @foreach ($statement['overdue'] as $i => $r)
                        <li class="flex flex-wrap justify-between gap-2 px-5 py-2" wire:key="od-{{ $i }}">
                            <span>{{ $r['worker'] }} · <span class="font-mono text-xs">{{ $r['challan_no'] }}</span> of {{ Format::date($r['challan_date']) }} · {{ $r['item_name'] }}</span>
                            <span class="text-slate-700">{{ $qty($r['quantity']) }} {{ $r['uqc'] }} · {{ Format::inr($r['value']) }} · due back by {{ Format::date($r['due_back_by']) }}</span>
                        </li>
                    @endforeach
                </ul>
            </section>
        @endif
    @endif
</div>

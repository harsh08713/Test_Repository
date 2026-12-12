@php
    use App\Modules\Shared\Support\Format;
@endphp
<div class="space-y-5">
    <div class="flex flex-wrap items-start justify-between gap-3">
        <div class="max-w-3xl">
            <h1 class="text-2xl font-semibold text-slate-900">Commission runs</h1>
            <p class="mt-1 text-sm text-slate-500">A scheme calculated for a period, from the invoices and returns it covers. A run is checked, sent for approval and decided by somebody else; calculating an approved period again makes an adjustment that pays only the difference.</p>
        </div>
        <a href="{{ route('commission.plans') }}" wire:navigate class="btn-secondary">Schemes</a>
    </div>

    <x-status />

    @if ($canCalculate)
        <form wire:submit="calculateRun" class="card card-body flex flex-wrap items-end gap-3 text-sm" novalidate>
            <div class="min-w-48"><label for="cr-plan" class="label">Scheme</label><select id="cr-plan" wire:model="planChoice" class="input"><option value="">Choose…</option>@foreach ($plans as $id => $name)<option value="{{ $id }}">{{ $name }}</option>@endforeach</select>@error('planChoice')<p class="error">{{ $message }}</p>@enderror</div>
            <div><label for="cr-from" class="label">From</label><input id="cr-from" type="date" wire:model="from" class="input"></div>
            <div><label for="cr-to" class="label">To</label><input id="cr-to" type="date" wire:model="to" class="input"></div>
            <button type="submit" class="btn-primary" wire:loading.attr="disabled">Calculate</button>
            @error('period')<p class="error w-full">{{ $message }}</p>@enderror
        </form>
    @endif

    <div class="card">
        <div class="table-wrap">
            <table class="data-table">
                <thead><tr><th>Run</th><th>Period</th><th class="text-right">Sales counted</th><th class="text-right">Commission</th><th class="text-right">Pays</th><th>Approval</th></tr></thead>
                <tbody>
                    @forelse ($runs as $run)
                        <tr wire:key="run-{{ $run->id }}" @class(['text-slate-400' => ! $run->isCurrent()])>
                            <td><a href="{{ route('commission.runs.show', $run) }}" wire:navigate class="font-mono text-xs font-medium text-brand-700 hover:underline">{{ $run->run_number }}</a><span class="block text-xs text-slate-500">{{ $run->plan?->name }}</span></td>
                            <td class="tabular-nums">{{ Format::date($run->period_from) }} – {{ Format::date($run->period_to) }}</td>
                            <td class="text-right tabular-nums">₹ {{ Format::number($run->base_amount, 2) }}</td>
                            <td class="text-right tabular-nums">₹ {{ Format::number($run->commission_amount, 2) }}</td>
                            <td class="text-right tabular-nums font-medium">₹ {{ Format::number($run->payable_amount, 2) }}</td>
                            <td>{{ $run->isCurrent() ? $run->approval_status->label() : 'Replaced by a newer calculation' }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="6" class="py-10 text-center text-slate-500">No run yet.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if ($runs->hasPages())<div class="border-t border-slate-100 px-5 py-3">{{ $runs->links() }}</div>@endif
    </div>
</div>

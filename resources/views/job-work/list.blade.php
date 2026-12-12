@php
    $qty = fn ($v) => rtrim(rtrim((string) $v, '0'), '.') ?: '0';
    $badges = ['draft' => 'bg-slate-100 text-slate-700', 'sent' => 'bg-amber-100 text-amber-800', 'completed' => 'bg-emerald-100 text-emerald-800', 'cancelled' => 'bg-slate-100 text-slate-500'];
@endphp
<div class="space-y-5">
    <div class="flex flex-wrap items-center justify-between gap-3">
        <div class="max-w-3xl">
            <h1 class="text-2xl font-semibold text-slate-900">Job work</h1>
            <p class="mt-1 text-sm text-slate-500">Material sent to an outside processor (plating, machining, heat treatment…) on a delivery challan, followed while it is away, and the processed goods received back at the material they used plus the job charge. Material still with a job worker is the company’s; it is due back within a year of being sent.</p>
        </div>
        <div class="flex flex-wrap gap-2">
            <a href="{{ route('job-work.itc04') }}" wire:navigate class="btn-secondary">ITC-04 working</a>
            @if ($canCreate)<a href="{{ route('job-work.create') }}" wire:navigate class="btn-primary">New job work order</a>@endif
        </div>
    </div>

    <x-status />

    <div class="card">
        <div class="card-header flex-wrap gap-2">
            <x-filters :values="[$state, $branch]" id="job-work-filters">
            <x-slot:primary>
                <label for="jw-q" class="sr-only">Search</label>
                <input id="jw-q" type="search" wire:model.live.debounce.400ms="search" class="input w-full sm:w-64" placeholder="Number, job worker, process or item" autocomplete="off">
            </x-slot:primary>
            <label for="jw-state" class="sr-only">State</label>
            <select id="jw-state" wire:model.live="state" class="input w-full sm:w-48">
                <option value="">Every state</option>
                <option value="late">Past the expected return</option>
                @foreach ($states as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach
            </select>
            <label for="jw-branch" class="sr-only">Branch</label>
            <select id="jw-branch" wire:model.live="branch" class="input w-full sm:w-44">
                <option value="">All my branches</option>
                @foreach ($branches as $id => $name)<option value="{{ $id }}">{{ $name }}</option>@endforeach
            </select>
            </x-filters>
        </div>
        <div class="table-wrap">
            <table class="data-table">
                <thead><tr><th>Order</th><th>Job worker</th><th>Process</th><th>Comes back as</th><th class="text-right">Expected</th><th class="text-right">Received</th><th class="text-right">With the job worker</th><th>Due back by</th><th>State</th></tr></thead>
                <tbody>
                    @forelse ($orders as $o)
                        @php $fo = $figures[$o->id]; @endphp
                        <tr wire:key="jw-{{ $o->id }}">
                            <td><a href="{{ route('job-work.show', $o) }}" wire:navigate class="font-medium text-brand-700 hover:underline">{{ $o->order_number }}</a><span class="block text-xs text-slate-500">{{ $o->order_date->format('d-m-Y') }} · {{ $o->location?->name }}</span></td>
                            <td>{{ $o->supplier_name }}</td>
                            <td>{{ $o->process }}</td>
                            <td>{{ $o->output_item_name }}</td>
                            <td class="text-right tabular-nums">{{ $qty($o->expected_quantity) }}</td>
                            <td class="text-right tabular-nums">{{ $qty($fo['good']) }}@if (bccomp($fo['rejected'], '0', 3) > 0)<span class="block text-xs text-rose-700">{{ $qty($fo['rejected']) }} rejected</span>@endif</td>
                            <td class="text-right tabular-nums">{{ bccomp($fo['with_worker_value'], '0', 2) > 0 ? '₹ '.number_format((float) $fo['with_worker_value'], 2) : '—' }}</td>
                            <td class="tabular-nums">{{ $fo['due_back_by'] ? \Illuminate\Support\Carbon::parse($fo['due_back_by'])->format('d-m-Y') : '—' }}@if ($fo['overdue'])<span class="block text-xs font-medium text-rose-700">overdue</span>@endif</td>
                            <td><span class="badge {{ $badges[$o->state] ?? '' }}">{{ $states[$o->state] ?? $o->state }}</span></td>
                        </tr>
                    @empty
                        <tr><td colspan="9" class="py-10 text-center text-slate-500">No job work orders yet.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if ($orders->hasPages())<div class="border-t border-slate-100 px-5 py-3">{{ $orders->links() }}</div>@endif
    </div>
</div>

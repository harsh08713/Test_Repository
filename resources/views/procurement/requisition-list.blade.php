@php use App\Modules\Shared\Support\Format; @endphp
<div class="space-y-5">
    <div class="flex flex-wrap items-center justify-between gap-3">
        <div class="max-w-3xl">
            <h1 class="text-2xl font-semibold text-slate-900">Purchase requisitions</h1>
            <p class="mt-1 text-sm text-slate-500">Departments ask for what they need. Once approved, Purchase orders it on purchase orders.</p>
        </div>
        @if ($canCreate)<a href="{{ route('procurement.requisitions.create') }}" wire:navigate class="btn-primary">New requisition</a>@endif
    </div>

    <x-status />

    <div class="card">
        <div class="card-header flex-wrap">
            <x-filters :values="[$status, $branch]" id="requisition-filters">
                <x-slot:primary>
                    <label for="rq-search" class="sr-only">Search</label>
                    <input id="rq-search" type="search" wire:model.live.debounce.300ms="search" placeholder="Number or purpose…" class="input max-w-xs">
                </x-slot:primary>

                <label for="rq-status" class="sr-only">Status</label>
                <select id="rq-status" wire:model.live="status" class="input w-48">
                    <option value="">Any state</option>
                    <option value="to_order">Approved, to order</option>
                    <option value="draft">Draft</option>
                    <option value="pending">Waiting for approval</option>
                    <option value="approved">Approved</option>
                    <option value="rejected">Rejected</option>
                    <option value="closed">Closed</option>
                    <option value="cancelled">Cancelled</option>
                </select>
                <label for="rq-branch" class="sr-only">Branch</label>
                <select id="rq-branch" wire:model.live="branch" class="input w-44">
                    <option value="">All my branches</option>
                    @foreach ($branches as $id => $name)<option value="{{ $id }}">{{ $name }}</option>@endforeach
                </select>
            </x-filters>
        </div>
        <div class="table-wrap">
            <table class="data-table">
                <thead><tr><th>Requisition</th><th>Needed by</th><th>Purpose</th><th>Branch</th><th>Raised by</th><th>State</th><th class="text-right">Estimate (₹)</th></tr></thead>
                <tbody>
                    @forelse ($requisitions as $r)
                        <tr wire:key="rq-{{ $r->id }}">
                            <td>
                                <a href="{{ route('procurement.requisitions.show', $r) }}" wire:navigate class="font-mono text-xs font-medium text-brand-700 hover:underline">{{ $r->requisition_number }}</a>
                                @if ($r->priority === 'urgent') <span class="badge bg-amber-100 text-amber-800">Urgent</span> @endif
                            </td>
                            <td class="tabular-nums">{{ $r->needed_by->format('d-m-Y') }}</td>
                            <td class="max-w-xs truncate text-slate-700">{{ $r->purpose }}@if ($r->department) <span class="text-xs text-slate-500">· {{ $r->department->name }}</span> @endif</td>
                            <td>{{ $r->location?->name }}</td>
                            <td>{{ $r->requester?->name }}</td>
                            <td>
                                @if (! $r->isOpen())
                                    <span class="badge bg-slate-200 text-slate-700">{{ ucfirst($r->state) }}</span>
                                @else
                                    <span class="badge {{ $r->approval_status->badge() }}">{{ $r->approval_status->label() }}</span>
                                @endif
                            </td>
                            <td class="text-right tabular-nums">{{ Format::number($r->estimated_value, 2) }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="7" class="py-10 text-center text-slate-500">No requisitions to show.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if ($requisitions->hasPages())<div class="border-t border-slate-200 px-5 py-3">{{ $requisitions->links() }}</div>@endif
    </div>
</div>

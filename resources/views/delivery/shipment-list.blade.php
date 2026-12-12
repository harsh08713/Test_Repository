<div class="space-y-5">
    <div class="flex flex-wrap items-center justify-between gap-3">
        <div class="max-w-3xl">
            <h1 class="text-2xl font-semibold text-slate-900">Deliveries</h1>
            <p class="mt-1 text-sm text-slate-500">Every shipment of an invoice on its way to the customer: who carries it, its tracking number, where it is now, when it was delivered and how long it took.</p>
        </div>
        @if ($canCreate)<a href="{{ route('delivery.shipments.create') }}" wire:navigate class="btn-primary">New shipment</a>@endif
    </div>

    <x-status />

    <div class="card">
        <div class="card-header flex-wrap">
            <x-filters :values="[$status, $carrier, $branch]" id="shipment-filters">
                <x-slot:primary>
                    <label for="sh-search" class="sr-only">Search</label>
                    <input id="sh-search" type="search" wire:model.live.debounce.300ms="search" placeholder="Number, AWB, customer, city, PIN, invoice…" class="input max-w-xs">
                </x-slot:primary>

                <label for="sh-status" class="sr-only">Status</label>
                <select id="sh-status" wire:model.live="status" class="input w-48">
                    <option value="">Any status</option>
                    <option value="on_the_way">On the way</option>
                    <option value="late">Late (past the promised date)</option>
                    @foreach ($statuses as $value => $label)<option value="{{ $value }}">{{ $label }}</option>@endforeach
                </select>
                <label for="sh-carrier" class="sr-only">Carrier</label>
                <select id="sh-carrier" wire:model.live="carrier" class="input w-44">
                    <option value="">Any carrier</option>
                    @foreach ($carriers as $id => $name)<option value="{{ $id }}">{{ $name }}</option>@endforeach
                </select>
                <label for="sh-branch" class="sr-only">Branch</label>
                <select id="sh-branch" wire:model.live="branch" class="input w-44">
                    <option value="">All my branches</option>
                    @foreach ($branches as $id => $name)<option value="{{ $id }}">{{ $name }}</option>@endforeach
                </select>
            </x-filters>
        </div>
        <div class="table-wrap">
            <table class="data-table">
                <thead><tr><th>Shipment</th><th>Customer</th><th>Carrier</th><th>Status</th><th>Promised by</th><th>Delivered</th></tr></thead>
                <tbody>
                    @forelse ($shipments as $s)
                        <tr wire:key="sh-{{ $s->id }}">
                            <td>
                                <a href="{{ route('delivery.shipments.show', $s) }}" wire:navigate class="font-mono text-xs font-medium text-brand-700 hover:underline">{{ $s->shipment_number }}</a>
                                <span class="block text-xs text-slate-500">invoice {{ $s->invoice?->invoice_number }}</span>
                            </td>
                            <td>{{ $s->customer_name }}<span class="block text-xs text-slate-500">{{ $s->city }} {{ $s->pin_code }}</span></td>
                            <td>{{ $s->carrier?->name }}@if ($s->tracking_number)<span class="block font-mono text-xs text-slate-500">{{ $s->tracking_number }}</span>@endif</td>
                            <td>
                                <x-delivery-status :status="$s->status" />
                                @if ($s->isLate($today))<span class="badge bg-rose-100 text-rose-800">Late</span>@endif
                            </td>
                            <td class="tabular-nums">{{ $s->promised_by->format('d-m-Y') }}</td>
                            <td class="tabular-nums">{{ $s->delivered_at?->format('d-m-Y H:i') ?? '—' }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="6" class="py-10 text-center text-slate-500">No shipments to show.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if ($shipments->hasPages())<div class="border-t border-slate-200 px-5 py-3">{{ $shipments->links() }}</div>@endif
    </div>
</div>

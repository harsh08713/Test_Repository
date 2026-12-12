@php
    use App\Modules\Portal\Services\PortalAccess;
    use App\Modules\Shared\Support\Format;
@endphp
<x-portal-layout :title="'Order '.$o->so_number">
    <div class="flex flex-wrap items-end justify-between gap-3">
        <div>
            <p class="text-sm text-slate-500"><a href="{{ route('portal.orders.index') }}" class="hover:text-brand-700">Orders</a></p>
            <h1 class="mt-1 text-2xl font-semibold text-slate-900">Order {{ $o->so_number }}</h1>
            <p class="mt-1 text-sm text-slate-600">{{ Format::date($o->order_date) }} · delivery by {{ Format::date($o->delivery_date) }}{{ $o->customer_po_number ? ' · your PO '.$o->customer_po_number : '' }} · <strong>{{ PortalAccess::orderLabel($o) }}</strong></p>
        </div>
        <div class="flex flex-wrap gap-2">
            <a href="{{ route('portal.orders.pdf', $o->id) }}" class="btn-secondary">Order acknowledgment (PDF)</a>
            @if (app(PortalAccess::class)->mayUseTickets(auth('portal')->user()))
                <a href="{{ route('portal.tickets.create', ['order' => $o->id]) }}" class="btn-secondary">Report a problem</a>
            @endif
        </div>
    </div>

    @if ($invoices->isNotEmpty())
        <p class="text-sm text-slate-700">Invoiced:
            @foreach ($invoices as $inv)
                <a href="{{ route('portal.invoices.show', $inv->id) }}" class="font-mono text-xs font-medium text-brand-700 underline">{{ $inv->invoice_number }}</a>{{ $loop->last ? '' : ',' }}
            @endforeach
        </p>
    @endif

    @include('portal.partials.lines', ['doc' => $o])
</x-portal-layout>

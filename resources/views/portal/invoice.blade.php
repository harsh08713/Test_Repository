@php
    use App\Modules\Portal\Services\PortalAccess;
    use App\Modules\Shared\Support\Format;
@endphp
<x-portal-layout :title="'Invoice '.$i->invoice_number">
    <div class="flex flex-wrap items-end justify-between gap-3">
        <div>
            <p class="text-sm text-slate-500"><a href="{{ route('portal.invoices.index') }}" class="hover:text-brand-700">Invoices</a></p>
            <h1 class="mt-1 text-2xl font-semibold text-slate-900">Invoice {{ $i->invoice_number }}</h1>
            <p class="mt-1 text-sm text-slate-600">{{ Format::date($i->invoice_date) }} · due {{ Format::date($i->due_date) }}{{ $i->customer_po_number ? ' · your PO '.$i->customer_po_number : '' }}{{ $i->status === 'cancelled' ? ' · cancelled' : '' }}</p>
        </div>
        <div class="flex flex-wrap gap-2">
            <a href="{{ route('portal.invoices.pdf', $i->id) }}" class="btn-secondary">Download PDF</a>
            @if (app(PortalAccess::class)->mayUseTickets(auth('portal')->user()))
                <a href="{{ route('portal.tickets.create', ['invoice' => $i->id]) }}" class="btn-secondary">Report a problem</a>
            @endif
        </div>
    </div>

    @if ($i->status === 'cancelled')
        <p class="rounded-md border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900">This invoice was cancelled{{ $i->cancelled_at ? ' on '.Format::date($i->cancelled_at) : '' }}. Nothing is due on it.</p>
    @endif

    @if ($einvoice)
        <section class="card" aria-labelledby="i-irn">
            <div class="card-header"><h2 id="i-irn" class="text-sm font-semibold text-slate-900">e-Invoice</h2></div>
            <dl class="grid gap-2 px-5 py-4 text-sm">
                <div><dt class="text-xs text-slate-500">IRN</dt><dd class="break-all font-mono text-xs">{{ $einvoice->irn }}</dd></div>
                @if ($einvoice->ack_no)<div><dt class="text-xs text-slate-500">Acknowledgement</dt><dd>{{ $einvoice->ack_no }}{{ $einvoice->ack_date ? ' · '.Format::dateTime($einvoice->ack_date) : '' }}</dd></div>@endif
            </dl>
        </section>
    @endif

    @if ($shipments->isNotEmpty())
        <section class="card" aria-labelledby="i-ship">
            <div class="card-header"><h2 id="i-ship" class="text-sm font-semibold text-slate-900">Delivery</h2></div>
            <ul class="divide-y divide-slate-100 text-sm">
                @foreach ($shipments as $s)
                    <li class="space-y-2 px-5 py-4" data-testid="portal-shipment">
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <p class="font-medium text-slate-900">{{ $s->shipment_number }} <x-delivery-status :status="$s->status" /></p>
                            @if ($link = $s->carrier?->trackingLink($s->tracking_number))
                                <a href="{{ $link }}" target="_blank" rel="noopener noreferrer" class="btn-secondary btn-sm">Track on {{ $s->carrier?->name }}</a>
                            @endif
                        </div>
                        <p class="text-slate-600">{{ $s->carrier?->name }}{{ $s->tracking_number ? ' · '.$s->tracking_number : '' }} · {{ $s->packages }} {{ $s->packages === 1 ? 'package' : 'packages' }} to {{ $s->city }} {{ $s->pin_code }}
                            · {{ $s->status === 'delivered' ? 'delivered '.Format::dateTime($s->delivered_at).($s->received_by ? ', received by '.$s->received_by : '') : 'expected by '.Format::date($s->promised_by) }}</p>
                        <ol class="space-y-1 border-l-2 border-slate-200 pl-3 text-xs text-slate-600">
                            @foreach ($s->events->reverse() as $e)
                                <li><span class="font-medium text-slate-800">{{ \App\Modules\Delivery\Models\Shipment::STATUSES[$e->status] ?? $e->status }}</span> · {{ Format::dateTime($e->occurred_at) }}{{ $e->location ? ' · '.$e->location : '' }}</li>
                            @endforeach
                        </ol>
                    </li>
                @endforeach
            </ul>
        </section>
    @endif

    @include('portal.partials.lines', ['doc' => $i])
</x-portal-layout>

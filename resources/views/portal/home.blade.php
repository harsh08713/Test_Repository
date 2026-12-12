@php
    use App\Modules\Portal\Services\PortalAccess;
    use App\Modules\Shared\Support\Format;
@endphp
<x-portal-layout title="Home">
    <div>
        <h1 class="text-2xl font-semibold text-slate-900">Hello, {{ $account->name }}</h1>
        <p class="mt-1 text-sm text-slate-600">{{ $customer }}</p>
    </div>

    <div class="grid gap-4 sm:grid-cols-3">
        <a href="{{ route('portal.quotations.index') }}" class="card block p-4 hover:border-brand-500"><span class="block text-xs uppercase text-slate-500">Quotations awaiting your answer</span><span class="mt-1 block text-2xl font-semibold text-slate-900">{{ $waitingCount }}</span></a>
        <a href="{{ route('portal.orders.index') }}" class="card block p-4 hover:border-brand-500"><span class="block text-xs uppercase text-slate-500">Orders confirmed, not yet invoiced</span><span class="mt-1 block text-2xl font-semibold text-slate-900">{{ $openOrders }}</span></a>
        @if ($tickets !== null)
            <a href="{{ route('portal.tickets.index') }}" class="card block p-4 hover:border-brand-500"><span class="block text-xs uppercase text-slate-500">Tickets being dealt with</span><span class="mt-1 block text-2xl font-semibold text-slate-900">{{ $ticketCount }}</span></a>
        @endif
    </div>

    @if ($waiting->isNotEmpty())
        <section class="card" aria-labelledby="h-waiting">
            <div class="card-header"><h2 id="h-waiting" class="text-sm font-semibold text-slate-900">Awaiting your answer</h2></div>
            <ul class="divide-y divide-slate-100 text-sm">
                @foreach ($waiting as $q)
                    <li class="flex flex-wrap items-center justify-between gap-2 px-5 py-3">
                        <a href="{{ route('portal.quotations.show', $q->id) }}" class="inline-flex min-h-8 items-center font-medium text-brand-700 hover:underline">{{ $q->displayNumber() }}</a>
                        <span class="text-slate-600">{{ Format::inr($q->grand_total) }} · valid until {{ Format::date($q->valid_until) }}</span>
                    </li>
                @endforeach
            </ul>
        </section>
    @endif

    <div class="grid gap-5 lg:grid-cols-2">
        <section class="card" aria-labelledby="h-orders">
            <div class="card-header"><h2 id="h-orders" class="text-sm font-semibold text-slate-900">Latest orders</h2><a href="{{ route('portal.orders.index') }}" class="inline-flex min-h-8 items-center text-xs text-brand-700 hover:underline">All orders</a></div>
            <ul class="divide-y divide-slate-100 text-sm">
                @forelse ($orders as $o)
                    <li class="flex flex-wrap items-center justify-between gap-2 px-5 py-3">
                        <a href="{{ route('portal.orders.show', $o->id) }}" class="inline-flex min-h-8 items-center font-mono text-xs font-medium text-brand-700 hover:underline">{{ $o->so_number }}</a>
                        <span class="text-slate-600">{{ Format::date($o->order_date) }} · {{ PortalAccess::orderLabel($o) }}</span>
                    </li>
                @empty
                    <li class="px-5 py-4 text-slate-500">No orders yet.</li>
                @endforelse
            </ul>
        </section>
        <section class="card" aria-labelledby="h-invoices">
            <div class="card-header"><h2 id="h-invoices" class="text-sm font-semibold text-slate-900">Latest invoices</h2><a href="{{ route('portal.invoices.index') }}" class="inline-flex min-h-8 items-center text-xs text-brand-700 hover:underline">All invoices</a></div>
            <ul class="divide-y divide-slate-100 text-sm">
                @forelse ($invoices as $i)
                    <li class="flex flex-wrap items-center justify-between gap-2 px-5 py-3">
                        <a href="{{ route('portal.invoices.show', $i->id) }}" class="inline-flex min-h-8 items-center font-mono text-xs font-medium text-brand-700 hover:underline">{{ $i->invoice_number }}</a>
                        <span class="text-slate-600">{{ Format::date($i->invoice_date) }} · {{ Format::inr($i->grand_total) }}{{ $i->status === 'cancelled' ? ' · cancelled' : '' }}</span>
                    </li>
                @empty
                    <li class="px-5 py-4 text-slate-500">No invoices yet.</li>
                @endforelse
            </ul>
        </section>
    </div>

    @if ($tickets !== null && $tickets->isNotEmpty())
        <section class="card" aria-labelledby="h-tickets">
            <div class="card-header"><h2 id="h-tickets" class="text-sm font-semibold text-slate-900">Tickets being dealt with</h2></div>
            <ul class="divide-y divide-slate-100 text-sm">
                @foreach ($tickets as $t)
                    <li class="flex flex-wrap items-center justify-between gap-2 px-5 py-3">
                        <span><a href="{{ route('portal.tickets.show', $t->id) }}" class="inline-flex min-h-8 items-center font-mono text-xs font-medium text-brand-700 hover:underline">{{ $t->ticket_number }}</a> {{ $t->subject }}</span>
                        <span class="text-slate-600">{{ PortalAccess::ticketLabel($t) }}</span>
                    </li>
                @endforeach
            </ul>
        </section>
    @endif
</x-portal-layout>

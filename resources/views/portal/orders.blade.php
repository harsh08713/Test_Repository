@php
    use App\Modules\Portal\Services\PortalAccess;
    use App\Modules\Shared\Support\Format;
@endphp
<x-portal-layout title="Orders">
    <div>
        <h1 class="text-2xl font-semibold text-slate-900">Orders</h1>
        <p class="mt-1 text-sm text-slate-600">Your orders we have confirmed, newest first, each with its order acknowledgment.</p>
    </div>

    <div class="card">
        <div class="table-wrap">
            <table class="min-w-full text-sm">
                <thead class="bg-slate-50 text-left text-xs uppercase text-slate-500">
                    <tr><th class="px-4 py-2">Order</th><th class="px-4 py-2">Date</th><th class="px-4 py-2">Your PO</th><th class="px-4 py-2">Delivery by</th><th class="px-4 py-2 text-right">Total</th><th class="px-4 py-2">Status</th></tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    @forelse ($orders as $o)
                        <tr>
                            <td class="px-4 py-2"><a href="{{ route('portal.orders.show', $o->id) }}" class="inline-flex min-h-8 items-center font-mono text-xs font-medium text-brand-700 hover:underline">{{ $o->so_number }}</a></td>
                            <td class="px-4 py-2">{{ Format::date($o->order_date) }}</td>
                            <td class="px-4 py-2">{{ $o->customer_po_number ?? '—' }}</td>
                            <td class="px-4 py-2">{{ Format::date($o->delivery_date) }}</td>
                            <td class="px-4 py-2 text-right">{{ Format::inr($o->grand_total) }}</td>
                            <td class="px-4 py-2">{{ PortalAccess::orderLabel($o) }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="6" class="px-4 py-6 text-center text-slate-500">No confirmed order yet.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if ($orders->hasPages())<div class="border-t border-slate-100 px-4 py-3">{{ $orders->links() }}</div>@endif
    </div>
</x-portal-layout>

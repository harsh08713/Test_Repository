@php
    use App\Modules\Shared\Support\Format;
@endphp
<x-portal-layout title="Invoices">
    <div>
        <h1 class="text-2xl font-semibold text-slate-900">Invoices</h1>
        <p class="mt-1 text-sm text-slate-600">Every invoice we have made for you, newest first.</p>
    </div>

    <div class="card">
        <div class="table-wrap">
            <table class="min-w-full text-sm">
                <thead class="bg-slate-50 text-left text-xs uppercase text-slate-500">
                    <tr><th class="px-4 py-2">Invoice</th><th class="px-4 py-2">Date</th><th class="px-4 py-2">Due</th><th class="px-4 py-2 text-right">Total</th><th class="px-4 py-2">Status</th></tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    @forelse ($invoices as $i)
                        <tr>
                            <td class="px-4 py-2"><a href="{{ route('portal.invoices.show', $i->id) }}" class="inline-flex min-h-8 items-center font-mono text-xs font-medium text-brand-700 hover:underline">{{ $i->invoice_number }}</a></td>
                            <td class="px-4 py-2">{{ Format::date($i->invoice_date) }}</td>
                            <td class="px-4 py-2">{{ Format::date($i->due_date) }}</td>
                            <td class="px-4 py-2 text-right">{{ Format::inr($i->grand_total) }}</td>
                            <td class="px-4 py-2">{{ $i->status === 'cancelled' ? 'Cancelled' : 'Issued' }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="5" class="px-4 py-6 text-center text-slate-500">No invoice yet.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if ($invoices->hasPages())<div class="border-t border-slate-100 px-4 py-3">{{ $invoices->links() }}</div>@endif
    </div>
</x-portal-layout>

@php
    use App\Modules\Shared\Support\Format;

    $qty = fn ($v) => rtrim(rtrim((string) $v, '0'), '.') === '' ? '0' : rtrim(rtrim((string) $v, '0'), '.');
@endphp
<section class="card" aria-labelledby="doc-lines">
    <div class="card-header"><h2 id="doc-lines" class="text-sm font-semibold text-slate-900">Items</h2></div>
    <div class="table-wrap">
        <table class="min-w-full text-sm">
            <thead class="bg-slate-50 text-left text-xs uppercase text-slate-500">
                <tr><th class="px-4 py-2">#</th><th class="px-4 py-2">Item</th><th class="px-4 py-2 text-right">Quantity</th><th class="px-4 py-2 text-right">Rate</th><th class="px-4 py-2 text-right">Taxable</th><th class="px-4 py-2 text-right">GST</th><th class="px-4 py-2 text-right">Amount</th></tr>
            </thead>
            <tbody class="divide-y divide-slate-100">
                @foreach ($doc->items as $line)
                    <tr>
                        <td class="px-4 py-2 text-slate-500">{{ $line->line_no }}</td>
                        <td class="px-4 py-2">{{ $line->item_name }}@if ($line->hsn_code)<span class="block text-xs text-slate-500">HSN {{ $line->hsn_code }}</span>@endif</td>
                        <td class="px-4 py-2 text-right">{{ $qty($line->quantity) }} {{ $line->unit?->code }}</td>
                        <td class="px-4 py-2 text-right">{{ Format::number($line->rate) }}@if (bccomp((string) $line->discount_percent, '0', 2) !== 0)<span class="block text-xs text-slate-500">less {{ $qty($line->discount_percent) }} %</span>@endif</td>
                        <td class="px-4 py-2 text-right">{{ Format::number($line->taxable_amount) }}</td>
                        <td class="px-4 py-2 text-right">{{ Format::number(bcadd(bcadd((string) $line->cgst_amount, (string) $line->sgst_amount, 2), (string) $line->igst_amount, 2)) }}<span class="block text-xs text-slate-500">{{ $qty($line->gst_rate) ?: '0' }} %</span></td>
                        <td class="px-4 py-2 text-right font-medium">{{ Format::number($line->line_total) }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
    <dl class="grid gap-1 border-t border-slate-200 px-5 py-3 text-sm sm:ml-auto sm:w-80">
        <div class="flex justify-between"><dt class="text-slate-600">Taxable value</dt><dd>{{ Format::number($doc->taxable_total) }}</dd></div>
        @if (bccomp((string) $doc->igst_total, '0', 2) !== 0)
            <div class="flex justify-between"><dt class="text-slate-600">IGST</dt><dd>{{ Format::number($doc->igst_total) }}</dd></div>
        @else
            <div class="flex justify-between"><dt class="text-slate-600">CGST</dt><dd>{{ Format::number($doc->cgst_total) }}</dd></div>
            <div class="flex justify-between"><dt class="text-slate-600">SGST</dt><dd>{{ Format::number($doc->sgst_total) }}</dd></div>
        @endif
        @if (bccomp((string) $doc->round_off, '0', 2) !== 0)
            <div class="flex justify-between"><dt class="text-slate-600">Rounding</dt><dd>{{ Format::number($doc->round_off) }}</dd></div>
        @endif
        <div class="flex justify-between border-t border-slate-200 pt-1 font-semibold"><dt>Total</dt><dd>{{ Format::inr($doc->grand_total) }}</dd></div>
    </dl>
</section>

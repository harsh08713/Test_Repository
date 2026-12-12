@php use App\Modules\InstalledBase\Models\UpgradeOfferBuyback; use App\Modules\Shared\Support\Format; $qty = fn ($v) => rtrim(rtrim((string) $v, '0'), '.') ?: '0'; @endphp
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>{{ $offer->offer_number }}</title>
    <style>
        body { font-family: 'DejaVu Sans', sans-serif; font-size: 9.5pt; color: #1e293b; }
        h1 { font-size: 15pt; margin: 0 0 2pt; }
        h2 { font-size: 10.5pt; margin: 12pt 0 4pt; }
        .muted { color: #64748b; }
        table { width: 100%; border-collapse: collapse; }
        th, td { padding: 4pt 5pt; border-bottom: 0.5pt solid #cbd5e1; vertical-align: top; text-align: left; }
        th { background: #f1f5f9; font-size: 8.5pt; }
        .num { text-align: right; white-space: nowrap; }
        .totals td { border: none; padding: 2pt 5pt; }
        .net td { border-top: 1pt solid #1e293b; font-weight: bold; font-size: 11pt; }
        .draft { color: #b45309; font-weight: bold; }
    </style>
</head>
<body>
    <table>
        <tr>
            <td style="border:none; width:60%;">
                <h1>{{ $company?->name }}</h1>
                <div class="muted">{{ $offer->location?->name }}{{ $offer->location?->city ? ', '.$offer->location->city : '' }}</div>
                @if ($gstin)<div>GSTIN {{ $gstin }}</div>@endif
            </td>
            <td style="border:none; text-align:right;">
                <div style="font-size:13pt; font-weight:bold;">Upgrade offer</div>
                <div>{{ $offer->offer_number }}</div>
                <div>Date {{ $offer->offer_date->format('d-m-Y') }}</div>
                <div>Valid until {{ $offer->valid_until->format('d-m-Y') }}</div>
                @unless ($final)<div class="draft">DRAFT — not yet approved</div>@endunless
            </td>
        </tr>
    </table>

    <h2>To</h2>
    <div><strong>{{ $offer->customer_name }}</strong></div>
    @if ($address)<div class="muted">{{ $address->line1 }}{{ $address->line2 ? ', '.$address->line2 : '' }}{{ $address->city ? ', '.$address->city : '' }} {{ $address->pin_code }}</div>@endif
    @if ($offer->customer?->gstin)<div>GSTIN {{ $offer->customer->gstin }}</div>@endif

    <h2>New machines</h2>
    <table>
        <thead><tr><th>#</th><th>Description</th><th class="num">Qty</th><th class="num">Rate (₹)</th><th class="num">Taxable (₹)</th><th class="num">GST</th><th class="num">Amount (₹)</th></tr></thead>
        <tbody>
            @foreach ($offer->items as $line)
                <tr>
                    <td>{{ $line->line_no }}</td>
                    <td>{{ $line->item_name }}</td>
                    <td class="num">{{ $qty($line->quantity) }} {{ $line->unit?->code }}</td>
                    <td class="num">{{ Format::number($line->rate, 2) }}</td>
                    <td class="num">{{ Format::number($line->taxable, 2) }}</td>
                    <td class="num">{{ $qty($line->gst_rate) }} %</td>
                    <td class="num">{{ Format::number($line->total, 2) }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    @if ($offer->buybacks->isNotEmpty())
        <h2>Buyback of your old machines</h2>
        <table>
            <thead><tr><th>#</th><th>Machine</th><th>Condition</th><th class="num">Buyback value (₹)</th></tr></thead>
            <tbody>
                @foreach ($offer->buybacks as $b)
                    <tr><td>{{ $b->line_no }}</td><td>{{ $b->description }}</td><td>{{ UpgradeOfferBuyback::CONDITIONS[$b->condition] ?? $b->condition }}</td><td class="num">{{ Format::number($b->buyback_value, 2) }}</td></tr>
                @endforeach
            </tbody>
        </table>
    @endif

    <table class="totals" style="width:55%; margin-left:45%; margin-top:10pt;">
        <tr><td>New machines before GST</td><td class="num">₹ {{ Format::number($offer->taxable_value, 2) }}</td></tr>
        <tr><td>GST ({{ $offer->supply_type === 'inter' ? 'IGST' : 'CGST + SGST' }})</td><td class="num">₹ {{ Format::number($offer->tax_amount, 2) }}</td></tr>
        <tr><td><strong>New machines with GST</strong></td><td class="num"><strong>₹ {{ Format::number($offer->grand_total, 2) }}</strong></td></tr>
        @if ($offer->buybacks->isNotEmpty())<tr><td>Less: buyback of old machines</td><td class="num">− ₹ {{ Format::number($offer->buyback_total, 2) }}</td></tr>@endif
        <tr class="net"><td>Net payable</td><td class="num">₹ {{ Format::number($offer->net_payable, 2) }}</td></tr>
    </table>

    @if ($offer->terms)
        <h2>Terms</h2>
        <div style="white-space: pre-line;">{{ $offer->terms }}</div>
    @endif
</body>
</html>

@php
    $qty = fn ($v) => rtrim(rtrim((string) $v, '0'), '.') ?: '0';
    $branchGstin = app(\App\Modules\Shared\Services\GstRegistrations::class)->forBranch((int) $rfq->location_id)['gstin'];
    $address = collect([$company?->address_line1, $company?->address_line2, trim(($company?->city ?? '').' '.($company?->pin_code ?? '')), $company?->state])->filter()->implode(', ');
    $deliver = collect([$rfq->location?->address_line1, $rfq->location?->address_line2, trim(($rfq->location?->city ?? '').' '.($rfq->location?->pin_code ?? '')), $rfq->location?->state])->filter()->implode(', ');
    $draft = $rfq->isDraft();
@endphp
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Request for quotation {{ $rfq->rfq_number }}</title>
    <style>
        @page { margin: 14mm 12mm; }
        body { font-family: 'DejaVu Sans', sans-serif; font-size: 9pt; color: #111; }
        h1 { font-size: 14pt; margin: 0 0 2mm; letter-spacing: .5px; }
        .muted { color: #555; }
        table { width: 100%; border-collapse: collapse; }
        .head td { vertical-align: top; padding: 0 0 3mm; }
        .box { border: 1px solid #999; padding: 2.5mm 3mm; }
        .lines th, .lines td { border: 1px solid #999; padding: 1.6mm 2mm; }
        .lines th { background: #f1f5f9; text-align: left; font-size: 8pt; }
        .num { text-align: right; }
        .note { margin-top: 4mm; font-size: 8pt; }
        .draft { color: #b91c1c; font-weight: bold; }
        .blank { color: #999; }
    </style>
</head>
<body>
    <table class="head">
        <tr>
            <td style="width:60%">
                <strong style="font-size:11pt">{{ $company?->legal_name ?: $company?->name }}</strong><br>
                @if ($address)<span class="muted">{{ $address }}</span><br>@endif
                @if ($branchGstin)GSTIN {{ $branchGstin }}@endif
            </td>
            <td style="width:40%; text-align:right">
                <h1>REQUEST FOR QUOTATION</h1>
                @if ($draft)<div class="draft">DRAFT — not sent yet</div>@endif
                <div style="margin-top:2mm">No. <strong>{{ $rfq->rfq_number }}</strong></div>
                <div>Date {{ $rfq->rfq_date->format('d-m-Y') }}</div>
                <div><strong>Please reply by {{ $rfq->reply_by->format('d-m-Y') }}</strong></div>
            </td>
        </tr>
    </table>

    <table style="margin-bottom:4mm"><tr>
        <td class="box" style="width:48%; vertical-align:top">
            <div class="muted">To</div>
            <strong>{{ $asked->supplier_name }}</strong><br>
            @if ($asked->supplier?->gstin)GSTIN {{ $asked->supplier->gstin }}@endif
        </td>
        <td style="width:4%"></td>
        <td class="box" style="width:48%; vertical-align:top">
            <div class="muted">Goods to be delivered to</div>
            <strong>{{ $rfq->location?->name }}</strong>
            @if ($deliver)<br>{{ $deliver }}@endif
            @if ($rfq->needed_by)<div style="margin-top:1.5mm">Needed by {{ $rfq->needed_by->format('d-m-Y') }}</div>@endif
        </td>
    </tr></table>

    <p>Please quote your best price for the items below: the price per unit before GST, the GST rate, how many days you need to deliver, and until when your price holds.</p>

    <table class="lines">
        <thead><tr><th style="width:5%">#</th><th>Item</th><th style="width:10%">HSN</th><th class="num" style="width:11%">Quantity</th><th style="width:7%">Unit</th><th style="width:14%">Price per unit (₹)</th><th style="width:9%">GST %</th><th style="width:11%">Delivery (days)</th></tr></thead>
        <tbody>
            @foreach ($rfq->items as $line)
                <tr>
                    <td>{{ $line->line_no }}</td>
                    <td>{{ $line->item_name }}@if ($line->item?->code)<br><span class="muted">{{ $line->item->code }}</span>@endif @if ($line->notes)<br><span class="muted">{{ $line->notes }}</span>@endif</td>
                    <td>{{ $line->item?->hsn_code ?: '—' }}</td>
                    <td class="num">{{ $qty($line->quantity) }}</td>
                    <td>{{ $line->unit?->code }}</td>
                    <td class="blank">&nbsp;</td>
                    <td class="blank">&nbsp;</td>
                    <td class="blank">&nbsp;</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    @if ($rfq->terms)
        <div class="note"><strong>Terms</strong><br>{!! nl2br(e($rfq->terms)) !!}</div>
    @endif

    <div class="note muted">
        Your quotation number, its date, its validity and your payment terms: ____________________________________________<br><br>
        This is a request for prices, not an order. An order is placed only by our purchase order.
    </div>
</body>
</html>

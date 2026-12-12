@php
    $qty = fn ($v) => rtrim(rtrim((string) $v, '0'), '.') ?: '0';
    $total = $lines->reduce(fn (string $c, $m) => bcadd($c, (string) $m->value, 2), '0.00');
    $branchGstin = app(\App\Modules\Shared\Services\GstRegistrations::class)->forBranch((int) $order->location_id)['gstin'];
    $address = collect([$company?->address_line1, $company?->address_line2, trim(($company?->city ?? '').' '.($company?->pin_code ?? '')), $company?->state])->filter()->implode(', ');
@endphp
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Delivery challan {{ $dispatch->challan_no }}</title>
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
        .sign td { padding-top: 16mm; width: 50%; font-size: 8pt; }
    </style>
</head>
<body>
    <table class="head">
        <tr>
            <td style="width:60%">
                <strong style="font-size:11pt">{{ $company?->legal_name ?: $company?->name }}</strong><br>
                @if ($address)<span class="muted">{{ $address }}</span><br>@endif
                @if ($branchGstin)GSTIN {{ $branchGstin }}@endif
                <div class="muted">Dispatched from: {{ $order->location?->name }}</div>
            </td>
            <td style="width:40%; text-align:right">
                <h1>DELIVERY CHALLAN</h1>
                <div>for job work — not a sale</div>
                <div style="margin-top:2mm">No. <strong>{{ $dispatch->challan_no }}</strong></div>
                <div>Date {{ $dispatch->recorded_at->format('d-m-Y') }}</div>
                <div class="muted">Order {{ $order->order_number }}</div>
            </td>
        </tr>
    </table>

    <table style="margin-bottom:4mm"><tr>
        <td class="box" style="width:55%; vertical-align:top">
            <div class="muted">To (job worker)</div>
            <strong>{{ $order->supplier_name }}</strong><br>
            @if ($order->supplier?->gstin)GSTIN {{ $order->supplier->gstin }}@else <span class="muted">GSTIN not on record</span>@endif
        </td>
        <td style="width:3%"></td>
        <td class="box" style="width:42%; vertical-align:top">
            <div class="muted">Process</div>
            <strong>{{ $order->process }}</strong><br>
            To come back as {{ $order->output_item_name }} ({{ $qty($order->expected_quantity) }} expected) by {{ $order->expected_date->format('d-m-Y') }}
        </td>
    </tr></table>

    <table class="lines">
        <thead><tr><th style="width:6%">#</th><th>Item</th><th style="width:12%">HSN</th><th style="width:14%">Batch</th><th class="num" style="width:12%">Quantity</th><th style="width:8%">Unit</th><th class="num" style="width:15%">Value (₹)</th></tr></thead>
        <tbody>
            @foreach ($lines as $n => $m)
                <tr>
                    <td>{{ $n + 1 }}</td>
                    <td>{{ $m->line?->item_name }}@if ($m->line?->item?->code)<br><span class="muted">{{ $m->line->item->code }}</span>@endif</td>
                    <td>{{ $m->line?->item?->hsn_code ?: '—' }}</td>
                    <td>{{ $m->batch?->batch_no ?: '—' }}</td>
                    <td class="num">{{ $qty($m->quantity) }}</td>
                    <td>{{ $m->line?->item?->baseUnit?->code }}</td>
                    <td class="num">{{ number_format((float) $m->value, 2) }}</td>
                </tr>
            @endforeach
            <tr><td colspan="6" class="num"><strong>Total value of goods</strong></td><td class="num"><strong>{{ number_format((float) $total, 2) }}</strong></td></tr>
        </tbody>
    </table>

    <div class="note">
        These goods remain the property of {{ $company?->legal_name ?: $company?->name }}. They are sent to the job worker for processing under section 143 of the Central Goods and Services Tax Act, 2017, without payment of tax,
        on this challan (rule 45 of the CGST Rules), and are to be brought back after processing — inputs within one year and capital goods within three years of being sent. The values shown are at cost, for the record and for transport.
    </div>

    <table class="sign"><tr>
        <td>For {{ $company?->legal_name ?: $company?->name }}<br><br>Authorised signatory</td>
        <td style="text-align:right">Received by (job worker)<br><br>Signature and date</td>
    </tr></table>
</body>
</html>

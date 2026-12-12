@php
    $qty = fn ($v) => rtrim(rtrim((string) $v, '0'), '.') ?: '0';
    $branchGstin = app(\App\Modules\Shared\Services\GstRegistrations::class)->forBranch((int) $return->location_id)['gstin'];
    $address = collect([$company?->address_line1, $company?->address_line2, trim(($company?->city ?? '').' '.($company?->pin_code ?? '')), $company?->state])->filter()->implode(', ');
    $final = $return->isApproved();
@endphp
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>{{ $final ? 'Debit note' : 'Draft return note' }} {{ $return->return_number }}</title>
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
                <div class="muted">Sent back from: {{ $return->location?->name }}</div>
            </td>
            <td style="width:40%; text-align:right">
                <h1>{{ $final ? 'RETURN NOTE AND DEBIT NOTE' : 'RETURN NOTE' }}</h1>
                @unless ($final)<div class="draft">DRAFT — not approved yet</div>@endunless
                <div style="margin-top:2mm">No. <strong>{{ $return->return_number }}</strong></div>
                <div>Date {{ $return->return_date->format('d-m-Y') }}</div>
                <div class="muted">Against goods receipt {{ $return->grn?->grn_number }}{{ $return->grn?->supplier_invoice_no ? ' · supplier invoice '.$return->grn->supplier_invoice_no : '' }}</div>
                <div class="muted">Purchase order {{ $return->purchaseOrder?->po_number }}</div>
            </td>
        </tr>
    </table>

    <table style="margin-bottom:4mm"><tr>
        <td class="box" style="width:55%; vertical-align:top">
            <div class="muted">To (supplier)</div>
            <strong>{{ $return->supplier_name }}</strong><br>
            @if ($return->supplier?->gstin)GSTIN {{ $return->supplier->gstin }}@else <span class="muted">GSTIN not on record</span>@endif
        </td>
        <td style="width:3%"></td>
        <td class="box" style="width:42%; vertical-align:top">
            <div class="muted">Reason</div>
            {{ $return->reason }}
            @if ($return->vehicle_no)<div style="margin-top:1.5mm">Vehicle {{ $return->vehicle_no }}</div>@endif
        </td>
    </tr></table>

    <table class="lines">
        <thead><tr><th style="width:5%">#</th><th>Item</th><th style="width:10%">HSN</th><th style="width:12%">Batch</th><th style="width:15%">Goes back</th><th class="num" style="width:11%">Quantity</th><th style="width:7%">Unit</th><th class="num" style="width:13%">Value (₹)</th></tr></thead>
        <tbody>
            @foreach ($return->items as $line)
                <tr>
                    <td>{{ $line->line_no }}</td>
                    <td>{{ $line->item_name }}@if ($line->item?->code)<br><span class="muted">{{ $line->item->code }}</span>@endif</td>
                    <td>{{ $line->item?->hsn_code ?: '—' }}</td>
                    <td>{{ $line->batch_no ?: '—' }}</td>
                    <td>{{ $line->kind === 'accepted' ? 'From stock' : 'Rejected at receipt' }}</td>
                    <td class="num">{{ $qty($line->quantity) }}</td>
                    <td>{{ $line->unit?->code }}</td>
                    <td class="num">{{ number_format((float) $line->amount, 2) }}</td>
                </tr>
            @endforeach
            <tr><td colspan="7" class="num"><strong>Total debited (before GST)</strong></td><td class="num"><strong>{{ number_format((float) $return->total_value, 2) }}</strong></td></tr>
        </tbody>
    </table>

    <div class="note">
        The goods above are returned to the supplier and their value is debited to the supplier’s account, at the rates of the purchase order they were received against.
        The values are before GST: tax on this debit note follows the supplier’s invoice and is settled in the accounts.
    </div>

    <table class="sign"><tr>
        <td>For {{ $company?->legal_name ?: $company?->name }}<br><br>Authorised signatory</td>
        <td style="text-align:right">Received by (supplier)<br><br>Signature and date</td>
    </tr></table>
</body>
</html>

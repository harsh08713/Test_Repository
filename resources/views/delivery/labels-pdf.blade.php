@php
    $from = collect([$shipment->location?->address_line1, $shipment->location?->address_line2, trim(($shipment->location?->city ?? '').' '.($shipment->location?->pin_code ?? ''))])->filter()->implode(', ');
@endphp
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Labels {{ $shipment->shipment_number }}</title>
    <style>
        @page { margin: 6mm; }
        body { font-family: 'DejaVu Sans', sans-serif; font-size: 9pt; color: #111; margin: 0; }
        .label { page-break-after: always; }
        .label:last-child { page-break-after: auto; }
        .muted { color: #555; font-size: 7.5pt; }
        .to { border: 1.5px solid #111; padding: 2.5mm 3mm; margin: 2mm 0; }
        .to-name { font-size: 12pt; font-weight: bold; }
        .pin { font-size: 15pt; font-weight: bold; letter-spacing: 1px; }
        table { width: 100%; border-collapse: collapse; }
        td { vertical-align: top; padding: 0; }
        .bars { height: 13mm; width: 70mm; }
        .count { font-size: 14pt; font-weight: bold; text-align: right; }
    </style>
</head>
<body>
@for ($n = 1; $n <= $count; $n++)
    <div class="label">
        <table><tr>
            <td><span class="muted">From</span><br><strong>{{ $company?->legal_name ?: $company?->name }}</strong><br><span class="muted">{{ $shipment->location?->name }}{{ $from ? ' · '.$from : '' }}</span></td>
            <td class="count" style="width:28mm">{{ $n }} of {{ $count }}</td>
        </tr></table>

        <div class="to">
            <span class="muted">Deliver to</span><br>
            <span class="to-name">{{ $shipment->customer_name }}</span><br>
            @if ($shipment->contact_name){{ $shipment->contact_name }}<br>@endif
            @foreach ($shipment->addressLines() as $line){{ $line }}<br>@endforeach
            @if ($shipment->contact_phone)Phone {{ $shipment->contact_phone }}<br>@endif
            <span class="pin">PIN {{ $shipment->pin_code }}</span>
        </div>

        <table><tr>
            <td>
                <span class="muted">Shipment</span> <strong>{{ $shipment->shipment_number }}</strong><br>
                <span class="muted">Invoice</span> {{ $shipment->invoice?->invoice_number }}<br>
                <span class="muted">Carrier</span> {{ $shipment->carrier?->name }}{{ $shipment->tracking_number ? ' · '.$shipment->tracking_number : '' }}
                @if ($shipment->weight_kg)<br><span class="muted">Weight</span> {{ rtrim(rtrim((string) $shipment->weight_kg, '0'), '.') }} kg (all packages)@endif
            </td>
        </tr></table>
        @if ($barcode)<div style="margin-top:2mm"><img class="bars" src="{{ $barcode }}" alt="Barcode {{ $shipment->shipment_number }}"></div>@endif
    </div>
@endfor
</body>
</html>

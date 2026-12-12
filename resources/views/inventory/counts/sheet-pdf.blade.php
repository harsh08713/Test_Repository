@php
    $qty = fn ($v) => $v === null ? '' : (rtrim(rtrim((string) $v, '0'), '.') ?: '0');
@endphp
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Count sheet {{ $count->count_number }}</title>
    <style>
        @page { margin: 12mm 10mm 14mm; }
        body { font-family: 'DejaVu Sans', sans-serif; font-size: 8.5pt; color: #111; }
        h1 { font-size: 13pt; margin: 0 0 1mm; }
        .muted { color: #555; }
        table { width: 100%; border-collapse: collapse; }
        .head td { vertical-align: top; padding: 0 0 3mm; }
        .lines th, .lines td { border: 1px solid #999; padding: 1.4mm 1.6mm; }
        .lines th { background: #f1f5f9; text-align: left; font-size: 7.5pt; }
        .lines tr { page-break-inside: avoid; }
        .num { text-align: right; }
        .write { height: 5mm; }
        .sign td { padding-top: 14mm; width: 33%; font-size: 8pt; }
    </style>
</head>
<body>
    <table class="head">
        <tr>
            <td style="width:60%">
                <strong style="font-size:10.5pt">{{ $company?->legal_name ?: $company?->name }}</strong><br>
                <span class="muted">Branch: {{ $count->location?->name }}</span><br>
                <span class="muted">{{ $count->coverageLabel() }}@if ($count->itemGroup): {{ $count->itemGroup->name }}@endif</span>
            </td>
            <td style="width:40%; text-align:right">
                <h1>STOCK COUNT SHEET</h1>
                <div>No. <strong>{{ $count->count_number }}</strong></div>
                <div>Date {{ $count->count_date->format('d-m-Y') }}</div>
                <div class="muted">Books as at {{ $count->snapshot_at->format('d-m-Y H:i') }}</div>
                @if ($hidden)<div><strong>Blind count</strong> — write what you find</div>@endif
            </td>
        </tr>
    </table>

    <table class="lines">
        <thead>
            <tr>
                <th style="width:5%">#</th><th style="width:14%">Code</th><th>Item</th><th style="width:13%">Batch</th><th style="width:7%">Unit</th>
                @unless ($hidden)<th class="num" style="width:10%">Books</th>@endunless
                <th class="num" style="width:13%">Counted</th><th style="width:12%">Initials</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($lines as $i => $line)
                <tr>
                    <td class="write">{{ $i + 1 }}</td>
                    <td>{{ $line->item_code }}</td>
                    <td>{{ $line->item_name }}</td>
                    <td>{{ $line->batch_no }}</td>
                    <td>{{ $line->unit_code }}</td>
                    @unless ($hidden)<td class="num">{{ $qty($line->book_quantity) }}</td>@endunless
                    <td class="num">{{ $hidden ? '' : $qty($line->counted_quantity) }}</td>
                    <td></td>
                </tr>
            @empty
                <tr><td colspan="{{ $hidden ? 7 : 8 }}" class="muted">Nothing on this count yet: write down what you find, and add it to the count.</td></tr>
            @endforelse
            @for ($i = 0; $i < 5; $i++)
                <tr><td class="write"></td><td></td><td></td><td></td><td></td>@unless ($hidden)<td></td>@endunless<td></td><td></td></tr>
            @endfor
        </tbody>
    </table>
    <p class="muted" style="margin-top:2mm">Quantities in each item's base unit. The empty lines at the end are for stock found that is not on the list — add it to the count on the screen.</p>

    <table class="sign">
        <tr><td>Counted by</td><td>Checked by</td><td>Date and time</td></tr>
    </table>
</body>
</html>

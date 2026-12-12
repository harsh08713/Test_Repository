@php
    $small = $layout === 'small';
    $perPage = $small ? 1 : 24;
    // Sizes in millimetres. A cell's height is the room inside its padding: a table cell that is taller than the page (or the row) pushes its label onto another page.
    // Sheet: 3 × 8 labels of 64 × 33.9 mm (the usual 24-up A4 label sheet) inside margins a printer can reach. Roll: one 50 × 25 mm label per page, no margin.
    $cellW = $small ? 50 : 64;
    $cellH = $small ? 25 : 33.9;
    $pad = $small ? 1.2 : 1.8;
    $inW = $cellW - 2 * $pad;
    $inH = $cellH - 2 * $pad;
    $qrCol = $small ? 12.5 : 17;
    $qrSize = $small ? 11 : 15;
    $barW = $inW - $qrCol - 1;
    $barH = $small ? 8.5 : 12;
    $pages = array_chunk($labels, $perPage);
    $text = fn ($s, $n) => \Illuminate\Support\Str::limit((string) $s, $n, '…');
@endphp
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Labels</title>
    <style>
        @page { size: {{ $small ? '50mm 25mm' : 'A4' }}; margin: {{ $small ? '0' : '12mm 8mm' }}; }
        html, body { margin: 0; padding: 0; }
        * { box-sizing: border-box; }
        body { margin: 0; font-family: 'DejaVu Sans', Arial, sans-serif; color: #000; background: #fff; }
        .page { page-break-after: always; @if ($small) height: 25mm; overflow: hidden; @endif }
        .page:last-child { page-break-after: auto; }
        table.grid { border-collapse: collapse; width: {{ $cellW * ($small ? 1 : 3) }}mm; table-layout: fixed; }
        td.cell { width: {{ $cellW }}mm; height: {{ $inH }}mm; padding: {{ $pad }}mm; vertical-align: top; overflow: hidden; @if(! $small && ! $pdf) border: 1px dashed #cbd5e1; @endif }
        .label-box { width: {{ $inW }}mm; height: {{ $inH }}mm; overflow: hidden; }
        table.inner { width: 100%; border-collapse: collapse; }
        .title { font-size: {{ $small ? '6pt' : '8pt' }}; font-weight: bold; line-height: 1.15; max-height: {{ $small ? '5' : '8.5' }}mm; overflow: hidden; }
        .detail { font-size: {{ $small ? '5.5pt' : '7pt' }}; color: #111; }
        .code { font-size: {{ $small ? '6pt' : '8pt' }}; font-family: 'DejaVu Sans Mono', monospace; letter-spacing: .3px; }
        img.bars { width: {{ $barW }}mm; height: {{ $barH }}mm; display: block; margin-top: 0.8mm; }
        img.qr { width: {{ $qrSize }}mm; height: {{ $qrSize }}mm; }
        .bar-note { font-size: 6pt; color: #555; }
        @if (! $pdf)
            .toolbar { font-family: system-ui, sans-serif; margin: 12px; padding: 10px 14px; border: 1px solid #e2e8f0; border-radius: 8px; background: #f8fafc; font-size: 14px; }
            .toolbar button { font: inherit; padding: 6px 14px; border-radius: 6px; border: 1px solid #334155; background: #0f172a; color: #fff; cursor: pointer; }
            .toolbar .warn { margin-top: 8px; color: #92400e; }
            .screen-pad { padding: 0 12px 24px; }
            @media print { .toolbar { display: none; } .screen-pad { padding: 0; } td.cell { border: 0 !important; } }
        @endif
    </style>
</head>
<body>
@if (! $pdf)
    <div class="toolbar">
        <button type="button" onclick="window.print()">Print {{ count($labels) }} {{ \Illuminate\Support\Str::plural('label', count($labels)) }}</button>
        <span style="margin-left:10px;color:#475569">{{ $small ? 'Set the printer paper to 50 × 25 mm and the margins to none.' : 'Print on A4 at 100 % (no scaling) with margins set to default.' }}</span>
        @if ($skipped !== [])<div class="warn">Left out because there is no item code to print: {{ implode('; ', array_slice($skipped, 0, 8)) }}@if (count($skipped) > 8) and {{ count($skipped) - 8 }} more @endif.</div>@endif
        @if ($labels === [])<div class="warn">Nothing to print.</div>@endif
    </div>
    <div class="screen-pad">
@endif

@foreach ($pages as $page)
    <div class="page">
        <table class="grid">
            @foreach (array_chunk($page, $small ? 1 : 3) as $row)
                <tr>
                    @foreach ($row as $label)
                        <td class="cell">
                            <div class="label-box"><table class="inner"><tr>
                                <td style="vertical-align:top; width: {{ $barW }}mm">
                                    <div class="title">{{ $text($label['title'], $small ? 24 : 44) }}</div>
                                    @if ($label['barcode'])<img class="bars" src="{{ $label['barcode'] }}" alt="Barcode {{ $label['code'] }}">@else<div class="bar-note">too long or not plain text for a barcode: use the QR code</div>@endif
                                    <div class="code">{{ $text($label['code'], $small ? 22 : 30) }}</div>
                                    @if ($label['detail'])<div class="detail">{{ $text($label['detail'], 40) }}</div>@endif
                                </td>
                                <td style="width: {{ $qrCol }}mm; vertical-align:top; text-align:right"><img class="qr" src="{{ $label['qr'] }}" alt="QR code {{ $label['code'] }}"></td>
                            </tr></table></div>
                        </td>
                    @endforeach
                    @for ($i = count($row); $i < ($small ? 1 : 3); $i++)<td class="cell"></td>@endfor
                </tr>
            @endforeach
        </table>
    </div>
@endforeach

@if (! $pdf)
    </div>
@endif
</body>
</html>

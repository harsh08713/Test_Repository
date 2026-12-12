@php
    use App\Modules\Shared\Support\Format;
    $companyAddress = collect([$company?->address_line1, $company?->address_line2, trim(($company?->city ?? '').' '.($company?->pin_code ?? '')), $company?->state])->filter()->implode(', ');
@endphp
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Statement of account — {{ $ledger->name }}</title>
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
        .late { color: #b91c1c; }
        .totals td { padding: 1.2mm 2mm; }
        .note { margin-top: 5mm; font-size: 8.5pt; }
    </style>
</head>
<body>
    <table class="head">
        <tr>
            <td style="width:60%">
                <strong style="font-size:11pt">{{ $company?->legal_name ?: $company?->name }}</strong><br>
                @if ($companyAddress)<span class="muted">{{ $companyAddress }}</span><br>@endif
                @if ($company?->gstin)GSTIN {{ $company->gstin }}@endif
            </td>
            <td style="width:40%; text-align:right">
                <h1>STATEMENT OF ACCOUNT</h1>
                <div>As on {{ Format::date($as_on) }}</div>
            </td>
        </tr>
    </table>

    <table style="margin-bottom:4mm"><tr>
        <td class="box" style="width:60%; vertical-align:top">
            <div class="muted">To</div>
            <strong>{{ $ledger->legal_name ?: $ledger->name }}</strong><br>
            @if ($address)<span class="muted">{{ $address }}</span>@endif
            @if ($ledger->gstin)<br>GSTIN {{ $ledger->gstin }}@endif
        </td>
        <td style="width:3%"></td>
        <td class="box" style="width:37%; vertical-align:top">
            <table class="totals">
                <tr><td>Open bills</td><td class="num">₹ {{ Format::number($outstanding, 2) }}</td></tr>
                <tr><td>Of which overdue</td><td class="num {{ bccomp($overdue, '0', 2) > 0 ? 'late' : '' }}">₹ {{ Format::number($overdue, 2) }}</td></tr>
                @if (bccomp($on_account, '0', 2) > 0)<tr><td>Your payments not yet set against a bill</td><td class="num">− ₹ {{ Format::number($on_account, 2) }}</td></tr>@endif
                <tr><td><strong>Balance due</strong></td><td class="num"><strong>₹ {{ Format::number($net, 2) }}</strong></td></tr>
            </table>
        </td>
    </tr></table>

    <table class="lines">
        <thead><tr><th>Bill</th><th>Dated</th><th>Due</th><th class="num">Amount (₹)</th><th class="num">Received (₹)</th><th class="num">Due now (₹)</th><th class="num">Days overdue</th></tr></thead>
        <tbody>
            @forelse ($bills as $b)
                <tr>
                    <td>{{ $b['number'] }}</td>
                    <td>{{ Format::date($b['date']) }}</td>
                    <td>{{ Format::date($b['due']) }}</td>
                    <td class="num">{{ Format::number($b['amount'], 2) }}</td>
                    <td class="num">{{ bccomp($b['settled'], '0', 2) > 0 ? Format::number($b['settled'], 2) : '' }}</td>
                    <td class="num">{{ Format::number($b['outstanding'], 2) }}</td>
                    <td class="num {{ $b['days_overdue'] > 0 ? 'late' : '' }}">{{ $b['days_overdue'] > 0 ? $b['days_overdue'] : '—' }}</td>
                </tr>
            @empty
                <tr><td colspan="7" class="muted">No bills are open.</td></tr>
            @endforelse
        </tbody>
    </table>

    @if ($money !== [])
        <p style="margin-top:4mm"><strong>Payments and credit notes not yet set against a bill</strong></p>
        <table class="lines">
            <thead><tr><th>Reference</th><th>Dated</th><th class="num">Amount (₹)</th></tr></thead>
            <tbody>
                @foreach ($money as $m)
                    <tr><td>{{ $m['number'] }}</td><td>{{ Format::date($m['date']) }}</td><td class="num">{{ Format::number($m['unallocated'], 2) }}</td></tr>
                @endforeach
            </tbody>
        </table>
    @endif

    <p class="note">Please arrange payment of the bills past their due date. If you have paid already, thank you — please send us the payment's reference so that we can set it against the right bill. If this statement does not agree with your books, let us know.</p>
</body>
</html>

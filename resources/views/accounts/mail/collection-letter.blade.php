<!doctype html>
<html lang="en">
<body style="font-family: Arial, Helvetica, sans-serif; font-size: 14px; color: #1e293b;">
    <p>Dear {{ $customerName }},</p>

    @if ($note)
        <p style="white-space: pre-line;">{{ $note }}</p>
    @else
        <p>Please find attached your statement of account with us: the bills that are open, their due dates, and any payment of yours not yet set against a bill.</p>
    @endif

    <p>
        Open bills: <strong>₹{{ \App\Modules\Shared\Support\Format::number($outstanding, 2) }}</strong>
        @if (bccomp($overdue, '0', 2) > 0)<br>Of which past the due date: <strong>₹{{ \App\Modules\Shared\Support\Format::number($overdue, 2) }}</strong>@endif
    </p>

    <p>If a payment has crossed this e-mail, thank you, and please let us know its reference so that we can set it against the right bill. If anything in the statement does not agree with your books, please reply to this e-mail.</p>

    <p>
        Regards,<br>
        {{ $senderName }}<br>
        {{ $companyName }}
    </p>
</body>
</html>

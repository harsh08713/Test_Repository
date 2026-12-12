<?php

namespace App\Modules\Sales\Services\Gst;

use App\Modules\Sales\Models\SalesInvoice;
use App\Modules\Shared\Rules\Gstin;

/**
 * The GST e-invoice of a sales invoice, in the government's e-invoice JSON schema (version 1.1), ready to upload to the Invoice Registration Portal — and every reason the portal would
 * refuse it, worked out first. It builds and checks only; nothing is saved or sent (`GstFilingService` keeps the file).
 *
 * Only an invoice to a **registered buyer** (a valid GSTIN: B2B) is e-invoiced. Seller, buyer, place of supply, lines and totals are the invoice's own copies. Amounts are written as JSON numbers
 * from the invoice's decimal figures.
 */
final class EInvoicePayload
{
    public const SCHEMA_VERSION = '1.1';

    public function __construct(private readonly InvoiceFacts $facts) {}

    /**
     * @return array{payload: array<string, mixed>|null, problems: list<string>, notes: list<string>}
     */
    public function build(SalesInvoice $invoice): array
    {
        $f = $this->facts->of($invoice);
        $problems = $this->facts->commonProblems($f);
        $notes = [];

        if (! Gstin::isValid($f['buyer']['gstin'])) {
            $problems[] = 'The customer has no valid GSTIN on the invoice: an e-invoice is made only for a registered buyer (B2B). A sale to an unregistered buyer needs no IRN.';
        }

        foreach ($f['lines'] as $line) {
            if ($line['uqc'] === 'OTH') {
                $notes[] = "Line {$line['no']}: the unit “{$line['unit']}” has no GST unit code, so it is sent as OTH (others).";
            }
        }

        if ($invoice->invoice_date->diffInDays(now(), false) > 30) {
            $notes[] = 'The invoice is more than 30 days old: a business with a turnover of ₹10 crore or more cannot register it now.';
        }

        if ($problems !== []) {
            return ['payload' => null, 'problems' => $problems, 'notes' => $notes];
        }

        $n = fn (string $v): float|int => InvoiceFacts::number($v);
        $party = fn (array $p, bool $withContact) => array_filter([
            'Gstin' => $p['gstin'], 'LglNm' => mb_substr($p['name'], 0, 100), 'Addr1' => mb_substr($p['line1'], 0, 100), 'Addr2' => $p['line2'] === '' ? null : mb_substr($p['line2'], 0, 100),
            'Loc' => mb_substr($p['city'], 0, 50), 'Pin' => (int) $p['pin'], 'Stcd' => $p['state'],
            'Ph' => $withContact && strlen((string) ($p['phone'] ?? '')) >= 6 ? mb_substr((string) $p['phone'], 0, 12) : null,
            'Em' => $withContact && filter_var($p['email'] ?? '', FILTER_VALIDATE_EMAIL) !== false ? mb_substr((string) $p['email'], 0, 100) : null,
        ], fn ($v) => $v !== null);

        $payload = [
            'Version' => self::SCHEMA_VERSION,
            'TranDtls' => ['TaxSch' => 'GST', 'SupTyp' => 'B2B', 'RegRev' => 'N', 'IgstOnIntra' => 'N'],
            'DocDtls' => ['Typ' => 'INV', 'No' => $invoice->invoice_number, 'Dt' => InvoiceFacts::date($invoice->invoice_date)],
            'SellerDtls' => $party($f['seller'], true),
            'BuyerDtls' => $party($f['buyer'], false) + ['Pos' => $f['pos']],
        ];

        if ($f['ship'] !== null) {
            $payload['ShipDtls'] = array_filter([
                'Gstin' => $f['buyer']['gstin'], 'LglNm' => mb_substr($f['buyer']['name'], 0, 100), 'Addr1' => mb_substr($f['ship']['line1'], 0, 100),
                'Addr2' => $f['ship']['line2'] === '' ? null : mb_substr($f['ship']['line2'], 0, 100), 'Loc' => mb_substr($f['ship']['city'] !== '' ? $f['ship']['city'] : $f['buyer']['city'], 0, 50),
                'Pin' => preg_match('/^[1-9]\d{5}$/', $f['ship']['pin']) === 1 ? (int) $f['ship']['pin'] : (int) $f['buyer']['pin'], 'Stcd' => $f['pos'],
            ], fn ($v) => $v !== null);
        }

        $payload['ItemList'] = array_map(fn (array $l): array => [
            'SlNo' => (string) $l['no'], 'PrdDesc' => mb_substr($l['name'], 0, 300), 'IsServc' => str_starts_with($l['hsn'], '99') ? 'Y' : 'N', 'HsnCd' => $l['hsn'],
            'Qty' => $n(bcadd($l['quantity'], '0', 3)), 'Unit' => $l['uqc'], 'UnitPrice' => $n(bcadd($l['rate'], '0', 3)),
            'TotAmt' => $n($l['gross']), 'Discount' => $n($l['discount']), 'AssAmt' => $n($l['taxable']), 'GstRt' => $n($l['gst_rate']),
            'IgstAmt' => $n($l['igst']), 'CgstAmt' => $n($l['cgst']), 'SgstAmt' => $n($l['sgst']), 'CesRt' => 0, 'CesAmt' => 0, 'CesNonAdvlAmt' => 0, 'StateCesRt' => 0, 'StateCesAmt' => 0,
            'StateCesNonAdvlAmt' => 0, 'OthChrg' => 0, 'TotItemVal' => $n($l['total']),
        ], $f['lines']);

        $payload['ValDtls'] = [
            'AssVal' => $n((string) $invoice->taxable_total), 'CgstVal' => $n((string) $invoice->cgst_total), 'SgstVal' => $n((string) $invoice->sgst_total), 'IgstVal' => $n((string) $invoice->igst_total),
            'CesVal' => 0, 'StCesVal' => 0, 'Discount' => 0, 'OthChrg' => 0, 'RndOffAmt' => $n((string) $invoice->round_off), 'TotInvVal' => $n((string) $invoice->grand_total),
        ];

        return ['payload' => $payload, 'problems' => [], 'notes' => $notes];
    }
}

<?php

namespace App\Modules\Sales\Services\Gst;

use App\Modules\Sales\Models\SalesInvoice;
use App\Modules\Shared\Rules\Gstin;

/**
 * The e-way bill of a sales invoice, in the e-way bill portal's JSON for bulk generation, with the transport details a person types (distance, mode, vehicle or transporter) — and every reason
 * the portal would refuse it, worked out first. It builds and checks only. A buyer with no GSTIN is "URP" (unregistered person).
 */
final class EWayBillPayload
{
    public const FILE_VERSION = '1.0.0621';

    /** Usually the value above which goods moving between states need an e-way bill (₹). States set their own limits for movement within the state. */
    public const USUAL_LIMIT = '50000';

    /** @var array<int, string> mode => label (PHP keeps '1'…'4' as integer keys; a string mode such as '1' still finds them) */
    public const MODES = ['1' => 'Road', '2' => 'Rail', '3' => 'Air', '4' => 'Ship'];

    public function __construct(private readonly InvoiceFacts $facts) {}

    /**
     * @param  array<string, mixed>  $transport  distance (km, 0 = let the portal work it out), mode (1–4), vehicle_no, transporter_id, transporter_name, doc_no, doc_date (Y-m-d)
     * @return array{payload: array<string, mixed>|null, problems: list<string>, notes: list<string>}
     */
    public function build(SalesInvoice $invoice, array $transport): array
    {
        $f = $this->facts->of($invoice);
        $problems = $this->facts->commonProblems($f);
        $notes = [];

        $distance = trim((string) ($transport['distance'] ?? ''));
        $mode = trim((string) ($transport['mode'] ?? '1'));
        $vehicle = strtoupper((string) preg_replace('/[\s\-]/', '', (string) ($transport['vehicle_no'] ?? '')));
        $transporterId = Gstin::normalise((string) ($transport['transporter_id'] ?? ''));
        $transporterName = trim((string) ($transport['transporter_name'] ?? ''));
        $docNo = trim((string) ($transport['doc_no'] ?? ''));
        $docDate = trim((string) ($transport['doc_date'] ?? ''));

        if (preg_match('/^\d{1,4}$/', $distance) !== 1 || (int) $distance > 4000) {
            $problems[] = 'Enter the distance in kilometres (0 to 4000; 0 lets the portal work it out from the two PIN codes).';
        }

        if (! isset(self::MODES[$mode])) {
            $problems[] = 'Choose how the goods travel: road, rail, air or ship.';
        }

        if ($transporterId !== '' && preg_match('/^\d{2}[A-Z0-9]{13}$/', $transporterId) !== 1) {   // a GSTIN or a 15-character transporter ID
            $problems[] = 'The transporter ID is a 15-character GSTIN or transporter ID.';
        }

        if ($mode === '1' && $vehicle === '' && $transporterId === '') {
            $problems[] = 'By road, give the vehicle number, or the transporter’s ID (who will add the vehicle later).';
        }

        if ($vehicle !== '' && preg_match('/^([A-Z]{2}\d{1,2}[A-Z]{0,3}\d{1,4}|TR[A-Z0-9]{6,13}|BP[A-Z0-9]{6,13}|\d{2}BH\d{4}[A-Z]{1,2})$/', $vehicle) !== 1) {
            $problems[] = 'The vehicle number does not look like one (for example GJ01AB1234).';
        }

        if (in_array($mode, ['2', '3', '4'], true) && ($docNo === '' || $docDate === '')) {
            $problems[] = 'By rail, air or ship, give the transport document number and date (railway receipt, airway bill, bill of lading).';
        }

        $docDateValue = null;

        if ($docDate !== '') {
            $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $docDate);
            if ($parsed === false || $parsed->format('Y-m-d') !== $docDate) {
                $problems[] = 'The transport document date is not a date.';
            } else {
                $docDateValue = $parsed;
            }
        }

        $buyerGstin = Gstin::isValid($f['buyer']['gstin']) ? $f['buyer']['gstin'] : 'URP';

        if (bccomp((string) $invoice->grand_total, self::USUAL_LIMIT, 2) <= 0) {
            $notes[] = 'The invoice is worth ₹'.number_format((float) $invoice->grand_total, 2).': below ₹50,000 an e-way bill is usually not needed (states set their own limit for movement within the state).';
        }

        if ($problems !== []) {
            return ['payload' => null, 'problems' => $problems, 'notes' => $notes];
        }

        $n = fn (string $v): float|int => InvoiceFacts::number($v);
        $ship = $f['ship'];

        $bill = array_filter([
            'userGstin' => $f['seller']['gstin'], 'supplyType' => 'O', 'subSupplyType' => 1, 'subSupplyDesc' => '', 'docType' => 'INV', 'docNo' => $invoice->invoice_number,
            'docDate' => InvoiceFacts::date($invoice->invoice_date),
            'fromGstin' => $f['seller']['gstin'], 'fromTrdName' => mb_substr($f['seller']['name'], 0, 100), 'fromAddr1' => mb_substr($f['seller']['line1'], 0, 120), 'fromAddr2' => mb_substr($f['seller']['line2'], 0, 120),
            'fromPlace' => mb_substr($f['seller']['city'], 0, 50), 'fromPincode' => (int) $f['seller']['pin'], 'fromStateCode' => (int) $f['seller']['state'], 'actFromStateCode' => (int) $f['seller']['state'],
            'toGstin' => $buyerGstin, 'toTrdName' => mb_substr($f['buyer']['name'], 0, 100),
            'toAddr1' => mb_substr($ship['line1'] ?? $f['buyer']['line1'], 0, 120), 'toAddr2' => mb_substr($ship['line2'] ?? $f['buyer']['line2'], 0, 120),
            'toPlace' => mb_substr($ship !== null && $ship['city'] !== '' ? $ship['city'] : $f['buyer']['city'], 0, 50),
            'toPincode' => (int) ($ship !== null && preg_match('/^[1-9]\d{5}$/', $ship['pin']) === 1 ? $ship['pin'] : $f['buyer']['pin']),
            'toStateCode' => $buyerGstin === 'URP' ? (int) $f['pos'] : (int) $f['buyer']['state'], 'actToStateCode' => (int) $f['pos'],
            'transactionType' => $ship !== null ? 2 : 1,   // 2 = bill to one place, ship to another
            'otherValue' => $n((string) $invoice->round_off), 'totalValue' => $n((string) $invoice->taxable_total),
            'cgstValue' => $n((string) $invoice->cgst_total), 'sgstValue' => $n((string) $invoice->sgst_total), 'igstValue' => $n((string) $invoice->igst_total),
            'cessValue' => 0, 'cessNonAdvolValue' => 0, 'totInvValue' => $n((string) $invoice->grand_total),
            'transMode' => (int) $mode, 'transDistance' => $distance, 'transporterId' => $transporterId === '' ? null : $transporterId,
            'transporterName' => $transporterName === '' ? null : mb_substr($transporterName, 0, 100), 'transDocNo' => $docNo === '' ? null : mb_substr($docNo, 0, 15),
            'transDocDate' => $docDateValue === null ? null : $docDateValue->format('d/m/Y'), 'vehicleNo' => $vehicle === '' ? null : $vehicle, 'vehicleType' => $vehicle === '' ? null : 'R',
        ], fn ($v) => $v !== null);

        $bill['itemList'] = array_map(fn (array $l): array => [
            'itemNo' => $l['no'], 'productName' => mb_substr($l['name'], 0, 100), 'productDesc' => mb_substr($l['name'], 0, 100), 'hsnCode' => (int) $l['hsn'],
            'quantity' => $n(bcadd($l['quantity'], '0', 3)), 'qtyUnit' => $l['uqc'], 'taxableAmount' => $n($l['taxable']),
            'sgstRate' => bccomp($l['sgst'], '0', 2) > 0 ? $n(bcdiv($l['gst_rate'], '2', 3)) : 0, 'cgstRate' => bccomp($l['cgst'], '0', 2) > 0 ? $n(bcdiv($l['gst_rate'], '2', 3)) : 0,
            'igstRate' => bccomp($l['igst'], '0', 2) > 0 ? $n($l['gst_rate']) : 0, 'cessRate' => 0, 'cessNonAdvol' => 0,
        ], $f['lines']);

        return ['payload' => ['version' => self::FILE_VERSION, 'billLists' => [$bill]], 'problems' => [], 'notes' => $notes];
    }
}

<?php

namespace App\Modules\Sales\Services\Gst;

use App\Modules\Sales\Models\SalesInvoice;
use App\Modules\Shared\Models\Company;
use App\Modules\Shared\Models\Location;
use App\Modules\Shared\Models\Scopes\Tenancy;
use App\Modules\Shared\Rules\Gstin;
use Illuminate\Support\Facades\DB;

/**
 * Everything a GST file needs about one invoice, read once: the seller (the company, with the address of the branch the goods leave from when it has one), the buyer, the place of supply and the
 * lines with their unit codes. It reads the invoice's own copies (its GSTINs, addresses and figures were copied when it was made), never the masters as they are today.
 */
final class InvoiceFacts
{
    /**
     * @return array{
     *     invoice: SalesInvoice, seller: array{gstin: string, name: string, line1: string, line2: string, city: string, pin: string, state: string, phone: string, email: string},
     *     buyer: array{gstin: string, name: string, line1: string, line2: string, city: string, pin: string, state: string},
     *     ship: array{line1: string, line2: string, city: string, pin: string}|null, pos: string,
     *     lines: list<array{no: int, name: string, hsn: string, quantity: string, unit: string, uqc: string, rate: string, gross: string, discount: string, taxable: string, gst_rate: string, cgst: string, sgst: string, igst: string, total: string}>
     * }
     */
    public function of(SalesInvoice $invoice): array
    {
        $company = Company::query()->find($invoice->company_id);
        $branch = Location::withoutGlobalScopes(Tenancy::SCOPES)->find($invoice->location_id);   // the invoice's own branch, whoever is looking
        $useBranch = $branch !== null && trim((string) $branch->address_line1) !== '';
        $text = fn (mixed $v): string => trim((string) preg_replace('/\s+/u', ' ', (string) $v));

        $supplierGstin = Gstin::normalise($invoice->supplier_gstin ?: $company?->gstin);
        $buyerGstin = Gstin::normalise($invoice->customer_gstin);

        $units = DB::table('units')->whereIn('id', $invoice->items()->pluck('unit_id')->all())->pluck('code', 'id');
        $lines = [];

        foreach ($invoice->items()->orderBy('line_no')->get() as $line) {
            $unit = (string) ($units[$line->unit_id] ?? '');
            $lines[] = [
                'no' => (int) $line->line_no, 'name' => $text($line->item_name), 'hsn' => preg_replace('/\D/', '', (string) $line->hsn_code) ?? '',
                'quantity' => (string) $line->quantity, 'unit' => $unit, 'uqc' => GstUnitCodes::for($unit), 'rate' => (string) $line->rate,
                'gross' => (string) $line->gross_amount, 'discount' => (string) $line->discount_amount, 'taxable' => (string) $line->taxable_amount, 'gst_rate' => (string) $line->gst_rate,
                'cgst' => (string) $line->cgst_amount, 'sgst' => (string) $line->sgst_amount, 'igst' => (string) $line->igst_amount, 'total' => (string) $line->line_total,
            ];
        }

        $ship = null;

        if (trim((string) $invoice->ship_line1) !== '' && [$invoice->ship_line1, $invoice->ship_city, $invoice->ship_pin_code] !== [$invoice->bill_line1, $invoice->bill_city, $invoice->bill_pin_code]) {
            $ship = ['line1' => $text($invoice->ship_line1), 'line2' => $text($invoice->ship_line2), 'city' => $text($invoice->ship_city), 'pin' => $text($invoice->ship_pin_code)];
        }

        return [
            'invoice' => $invoice,
            'seller' => [
                'gstin' => $supplierGstin, 'name' => $text($company?->legal_name ?: $company?->name),
                'line1' => $text($useBranch ? $branch->address_line1 : $company?->address_line1), 'line2' => $text($useBranch ? $branch->address_line2 : $company?->address_line2),
                'city' => $text($useBranch ? $branch->city : $company?->city), 'pin' => $text($useBranch ? $branch->pin_code : $company?->pin_code),
                'state' => $supplierGstin !== '' ? Gstin::stateCode($supplierGstin) : $text($invoice->supplier_state_code ?: $company?->state_code),
                'phone' => preg_replace('/\D/', '', (string) $company?->phone) ?? '', 'email' => $text($company?->email),
            ],
            'buyer' => [
                'gstin' => $buyerGstin, 'name' => $text($invoice->party_name), 'line1' => $text($invoice->bill_line1), 'line2' => $text($invoice->bill_line2),
                'city' => $text($invoice->bill_city), 'pin' => $text($invoice->bill_pin_code), 'state' => $buyerGstin !== '' ? Gstin::stateCode($buyerGstin) : '',
            ],
            'ship' => $ship,
            'pos' => (string) DB::table('states')->where('id', $invoice->place_of_supply_state_id)->value('gst_code'),
            'lines' => $lines,
        ];
    }

    /**
     * The checks both files share: the invoice, the document number, both parties' addresses, the lines and the totals.
     *
     * @param  array<string, mixed>  $facts
     * @return list<string>
     */
    public function commonProblems(array $facts): array
    {
        /** @var SalesInvoice $invoice */
        $invoice = $facts['invoice'];
        $problems = [];

        if ($invoice->status !== 'issued') {
            $problems[] = 'The invoice is cancelled.';
        }

        if (! Gstin::isValid($facts['seller']['gstin'])) {
            $problems[] = 'The company’s GSTIN is missing or not valid: set it on the company (Masters → Companies).';
        }

        if (preg_match('/^[A-Z1-9][A-Z0-9\/-]{0,15}$/', (string) $invoice->invoice_number) !== 1) {
            $problems[] = 'The invoice number '.$invoice->invoice_number.' is '.mb_strlen((string) $invoice->invoice_number).' characters: the portals take at most 16 (letters, digits, / and -). '
                .'Shorten the invoice number series (a shorter prefix, branch code or fewer digits) on Settings → Number series; invoices already numbered cannot be filed with this number.';
        }

        if ($invoice->invoice_date->isFuture()) {
            $problems[] = 'The invoice date is in the future.';
        }

        foreach (['seller' => 'The company’s (or the branch’s) address', 'buyer' => 'The customer’s billing address on the invoice'] as $who => $label) {
            $party = $facts[$who];

            if (mb_strlen($party['line1']) < 1 || mb_strlen($party['line1']) > 100) {
                $problems[] = "{$label} has no first line (1 to 100 characters).";
            }

            if (mb_strlen($party['city']) < 3 || mb_strlen($party['city']) > 50) {
                $problems[] = "{$label} has no city (3 to 50 characters).";
            }

            if (preg_match('/^[1-9]\d{5}$/', $party['pin']) !== 1) {
                $problems[] = "{$label} has no valid PIN code.";
            }
        }

        if ($facts['pos'] === '') {
            $problems[] = 'The place of supply has no GST state code.';
        } elseif ($facts['seller']['state'] !== '') {
            $within = $facts['seller']['state'] === $facts['pos'];

            if (! $within && (bccomp((string) $invoice->cgst_total, '0', 2) > 0 || bccomp((string) $invoice->sgst_total, '0', 2) > 0)) {
                $problems[] = "The invoice charges CGST and SGST, but the seller’s GSTIN is of state {$facts['seller']['state']} and the place of supply is state {$facts['pos']}: between states the tax is IGST. "
                    .'It was priced under the wrong registration — cancel the order and raise it again from a branch with its own GSTIN.';
            } elseif ($within && bccomp((string) $invoice->igst_total, '0', 2) > 0) {
                $problems[] = "The invoice charges IGST, but the seller’s GSTIN and the place of supply are both state {$facts['pos']}: within a state the tax is CGST and SGST. "
                    .'It was priced under the wrong registration — cancel the order and raise it again.';
            }
        }

        if ($facts['lines'] === []) {
            $problems[] = 'The invoice has no lines.';
        }

        foreach ($facts['lines'] as $line) {
            if (preg_match('/^\d{4}(\d{2}(\d{2})?)?$/', $line['hsn']) !== 1) {
                $problems[] = "Line {$line['no']} ({$line['name']}) has no HSN / SAC code of 4, 6 or 8 digits: set it on the item; the invoice keeps the code it was made with, so a new invoice is needed.";
            }
        }

        $sum = fn (string $key): string => array_reduce($facts['lines'], fn (string $c, array $l): string => bcadd($c, $l[$key], 2), '0.00');

        foreach (['taxable' => 'taxable_total', 'cgst' => 'cgst_total', 'sgst' => 'sgst_total', 'igst' => 'igst_total'] as $line => $total) {
            if (bccomp($sum($line), (string) $invoice->{$total}, 2) !== 0) {
                $problems[] = "The lines’ {$line} amounts do not add up to the invoice’s total.";
            }
        }

        return $problems;
    }

    /** dd/mm/yyyy, the portals' date format. */
    public static function date(\DateTimeInterface $date): string
    {
        return $date->format('d/m/Y');
    }

    /** A decimal string as a JSON number (only at the edge of the system: the figure itself was worked out in decimals). */
    public static function number(string $value): float|int
    {
        return str_contains($value, '.') ? (float) $value : (int) $value;
    }
}

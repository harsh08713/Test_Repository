<?php

namespace App\Modules\Sales\Services\Gst;

use App\Models\User;
use App\Modules\CRM\Exceptions\FieldRuleException;
use App\Modules\Sales\Models\GstDocument;
use App\Modules\Sales\Models\SalesInvoice;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The GST e-invoice and e-way bill of a sales invoice — the one door for `GstDocument`.
 *
 *  - **prepare** makes the file for the portal (`EInvoicePayload` / `EWayBillPayload`) and keeps it exactly as made; it refuses, listing every reason, when the portal would refuse it.
 *    Made again while it is only prepared, the file is replaced (audited); once registered it is not.
 *  - **register** records what the portal answered: the IRN, acknowledgement number and date of an e-invoice; the number, date and validity of an e-way bill.
 *  - **cancel** records that the document was cancelled (on the portal, for a registered one — an IRN within 24 hours) or that a prepared file is not used; a new one can then be made.
 *
 * Nothing is sent to the government from here: there is no portal connection yet (it needs a GST Suvidha Provider and credentials). The invoice row is locked first; one live document of a kind
 * per invoice is a unique key.
 */
final class GstFilingService
{
    public function __construct(private readonly EInvoicePayload $einvoice, private readonly EWayBillPayload $ewaybill) {}

    /**
     * @param  array<string, mixed>  $transport  for an e-way bill: distance, mode, vehicle_no, transporter_id, transporter_name, doc_no, doc_date
     *
     * @throws ValidationException listing why the portal would refuse it, under `problems`
     * @throws FieldRuleException
     */
    public function prepare(SalesInvoice $invoice, string $kind, array $transport, User $actor): GstDocument
    {
        if (! array_key_exists($kind, GstDocument::KINDS)) {
            throw new FieldRuleException('That is not a GST document this system makes.');
        }

        return DB::transaction(function () use ($invoice, $kind, $transport, $actor) {
            $fresh = SalesInvoice::query()->lockForUpdate()->findOrFail($invoice->getKey());
            $live = $this->live($fresh, $kind, lock: true);

            if ($live !== null && $live->state === 'registered') {
                throw new FieldRuleException(GstDocument::KINDS[$kind].' is already registered on the portal ('.($live->irn !== null ? 'IRN '.substr($live->irn, 0, 12).'…' : 'no. '.$live->ewb_no).'): cancel it first to make another.');
            }

            $built = $kind === 'einvoice' ? $this->einvoice->build($fresh) : $this->ewaybill->build($fresh, $transport);

            if ($built['payload'] === null) {
                throw ValidationException::withMessages(['problems' => $built['problems']]);
            }

            $file = json_encode($kind === 'einvoice' ? [$built['payload']] : $built['payload'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            $values = ['payload' => $file, 'payload_hash' => hash('sha256', $file), 'prepared_by' => $actor->getKey(), 'prepared_at' => now()];

            if ($live !== null) {
                $live->forceFill($values)->save();
                $doc = $live;
            } else {
                $doc = new GstDocument;
                $doc->forceFill(['company_id' => $fresh->company_id, 'location_id' => $fresh->location_id, 'sales_invoice_id' => $fresh->id, 'kind' => $kind, 'state' => 'prepared'] + $values)->save();
            }

            activity('gst')->causedBy($actor)->performedOn($fresh)->event($kind.'_prepared')->withProperties(['hash' => $values['payload_hash']])->log($kind.' prepared');

            return $doc->refresh();
        });
    }

    /**
     * @param  array<string, mixed>  $input  e-invoice: irn, ack_no, ack_date, signed_qr (optional) · e-way bill: ewb_no, ewb_date, valid_until
     *
     * @throws ValidationException
     * @throws FieldRuleException
     */
    public function register(GstDocument $doc, array $input, User $actor): GstDocument
    {
        $values = $doc->kind === 'einvoice' ? $this->irnInput($input) : $this->ewbInput($input);
        $qr = $doc->kind === 'einvoice' ? trim((string) ($input['signed_qr'] ?? '')) : '';

        return DB::transaction(function () use ($doc, $values, $qr, $actor) {
            $fresh = GstDocument::query()->lockForUpdate()->findOrFail($doc->getKey());

            if ($fresh->state !== 'prepared') {
                throw new FieldRuleException('Only a prepared file can be marked as registered.');
            }

            if ($fresh->kind === 'einvoice' && GstDocument::query()->where('irn', $values['irn'])->whereKeyNot($fresh->id)->where('state', '<>', 'cancelled')->exists()) {
                throw ValidationException::withMessages(['irn' => 'That IRN is already recorded on another invoice.']);
            }

            if ($qr !== '' && isset($values['irn'])) {
                $values['signed_qr'] = $this->checkedQr($qr, $values['irn'], $fresh->invoice()->firstOrFail());
            }

            $fresh->forceFill($values + ['state' => 'registered', 'registered_by' => $actor->getKey(), 'registered_at' => now()])->save();
            activity('gst')->causedBy($actor)->performedOn($fresh->invoice()->firstOrFail())->event($fresh->kind.'_registered')
                ->withProperties(array_filter(['irn' => $fresh->irn, 'ack_no' => $fresh->ack_no, 'ewb_no' => $fresh->ewb_no]))->log($fresh->kind.' registered');

            return $fresh->refresh();
        });
    }

    /**
     * Records the portal's signed QR code on an e-invoice that was registered without it — once; it is then printed on the invoice.
     *
     * @throws ValidationException
     * @throws FieldRuleException
     */
    public function addSignedQr(GstDocument $doc, string $token, User $actor): GstDocument
    {
        return DB::transaction(function () use ($doc, $token, $actor) {
            $fresh = GstDocument::query()->lockForUpdate()->findOrFail($doc->getKey());

            if ($fresh->kind !== 'einvoice' || $fresh->state !== 'registered' || $fresh->irn === null) {
                throw new FieldRuleException('A signed QR code is recorded on a registered e-invoice only.');
            }

            if ($fresh->signed_qr !== null) {
                throw new FieldRuleException('This e-invoice already has its signed QR code.');
            }

            $fresh->forceFill(['signed_qr' => $this->checkedQr(trim($token), $fresh->irn, $fresh->invoice()->firstOrFail())])->save();
            activity('gst')->causedBy($actor)->performedOn($fresh->invoice()->firstOrFail())->event('einvoice_qr_added')->withProperties(['irn' => $fresh->irn])->log('einvoice signed QR added');

            return $fresh->refresh();
        });
    }

    /** @throws ValidationException */
    private function checkedQr(string $token, string $irn, SalesInvoice $invoice): string
    {
        $problem = SignedQr::problem($token, $irn, $invoice->invoice_number, $invoice->supplier_gstin);

        if ($problem !== null) {
            throw ValidationException::withMessages(['signed_qr' => $problem]);
        }

        return $token;
    }

    /**
     * @throws ValidationException
     * @throws FieldRuleException
     */
    public function cancel(GstDocument $doc, string $reason, User $actor): GstDocument
    {
        $reason = trim((string) preg_replace('/\s+/u', ' ', $reason));

        if (mb_strlen($reason) < 3 || mb_strlen($reason) > 300) {
            throw ValidationException::withMessages(['reason' => 'Say why it is cancelled (3 to 300 characters).']);
        }

        return DB::transaction(function () use ($doc, $reason, $actor) {
            $fresh = GstDocument::query()->lockForUpdate()->findOrFail($doc->getKey());

            if ($fresh->state === 'cancelled') {
                throw new FieldRuleException('It is already cancelled.');
            }

            $fresh->forceFill(['state' => 'cancelled', 'cancel_reason' => $reason, 'cancelled_by' => $actor->getKey(), 'cancelled_at' => now()])->save();
            activity('gst')->causedBy($actor)->performedOn($fresh->invoice()->firstOrFail())->event($fresh->kind.'_cancelled')->withProperties(['reason' => $reason])->log($fresh->kind.' cancelled');

            return $fresh->refresh();
        });
    }

    /** The live (not cancelled) document of a kind for an invoice, if any. */
    public function live(SalesInvoice $invoice, string $kind, bool $lock = false): ?GstDocument
    {
        return GstDocument::query()->where('sales_invoice_id', $invoice->getKey())->where('kind', $kind)->where('state', '<>', 'cancelled')
            ->when($lock, fn ($q) => $q->lockForUpdate())->first();
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{irn: string, ack_no: string, ack_date: string}
     *
     * @throws ValidationException
     */
    private function irnInput(array $input): array
    {
        $irn = strtolower(trim((string) ($input['irn'] ?? '')));
        $ack = trim((string) ($input['ack_no'] ?? ''));
        $typed = (string) ($input['ack_date'] ?? '');
        $date = $this->moment($typed);
        $errors = [];

        if (preg_match('/^[a-f0-9]{64}$/', $irn) !== 1) {
            $errors['irn'] = 'The IRN is 64 letters and digits (0–9, a–f), as the portal shows it.';
        }

        if (preg_match('/^\d{10,20}$/', $ack) !== 1) {
            $errors['ack_no'] = 'The acknowledgement number is the digits the portal gave (10 to 20).';
        }

        if ($date === null) {
            $errors['ack_date'] = $this->moment($typed, future: true) !== null ? 'The acknowledgement date cannot be in the future.' : 'Enter the acknowledgement date (and time, if you have it).';
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return ['irn' => $irn, 'ack_no' => $ack, 'ack_date' => (string) $date];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{ewb_no: string, ewb_date: string, valid_until: string|null}
     *
     * @throws ValidationException
     */
    private function ewbInput(array $input): array
    {
        $no = preg_replace('/\s+/', '', (string) ($input['ewb_no'] ?? '')) ?? '';
        $typed = (string) ($input['ewb_date'] ?? '');
        $date = $this->moment($typed);
        $until = trim((string) ($input['valid_until'] ?? '')) === '' ? null : $this->moment((string) $input['valid_until'], future: true);
        $errors = [];

        if (preg_match('/^\d{12}$/', $no) !== 1) {
            $errors['ewb_no'] = 'The e-way bill number is 12 digits.';
        }

        if ($date === null) {
            $errors['ewb_date'] = $this->moment($typed, future: true) !== null ? 'The e-way bill date cannot be in the future.' : 'Enter the date the e-way bill was generated.';
        }

        if (trim((string) ($input['valid_until'] ?? '')) !== '' && ($until === null || ($date !== null && $until < $date))) {
            $errors['valid_until'] = 'The validity must be a date on or after the e-way bill date.';
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return ['ewb_no' => $no, 'ewb_date' => (string) $date, 'valid_until' => $until];
    }

    /** A date, or a date and time, as typed (Y-m-d, Y-m-d H:i or the browser's Y-m-dTH:i), as 'Y-m-d H:i:s'; null when it is not one, or is in the future unless `$future`. */
    private function moment(string $value, bool $future = false): ?string
    {
        $value = str_replace('T', ' ', trim($value));

        foreach (['!Y-m-d H:i:s', '!Y-m-d H:i', '!Y-m-d'] as $format) {
            $parsed = \DateTimeImmutable::createFromFormat($format, $value);

            if ($parsed !== false && $parsed->format(ltrim($format, '!')) === $value) {
                return ! $future && $parsed > now()->addMinutes(5) ? null : $parsed->format('Y-m-d H:i:s');
            }
        }

        return null;
    }
}

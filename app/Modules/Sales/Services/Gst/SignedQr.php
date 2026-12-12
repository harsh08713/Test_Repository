<?php

namespace App\Modules\Sales\Services\Gst;

/**
 * Reads the signed QR code the e-invoice portal (IRP) returns with an IRN: a JSON Web Token whose payload's `data` names the seller's GSTIN, the document number and date, the IRN and more.
 * It is printed on the invoice as a QR code exactly as received. Here it is only *read*, to check it belongs to the invoice it is recorded on (IRN, number, seller) — its signature is
 * **not** verified (that needs the portal's public key): said so on the page and in the docs.
 */
final class SignedQr
{
    public const MAX_LENGTH = 4000;

    /**
     * The claims of a signed QR code, or null when the text is not one.
     *
     * @return array<string, mixed>|null
     */
    public static function read(string $token): ?array
    {
        $token = trim($token);

        if ($token === '' || strlen($token) > self::MAX_LENGTH || preg_match('/^[A-Za-z0-9_-]+\.([A-Za-z0-9_-]+)\.[A-Za-z0-9_-]*$/', $token, $m) !== 1) {
            return null;
        }

        $json = base64_decode(strtr($m[1], '-_', '+/').str_repeat('=', (4 - strlen($m[1]) % 4) % 4), true);
        $claims = $json === false ? null : json_decode($json, true);

        if (! is_array($claims)) {
            return null;
        }

        $data = $claims['data'] ?? null;
        $data = is_string($data) ? json_decode($data, true) : $data;

        return is_array($data) ? $data : null;
    }

    /**
     * Why a signed QR code cannot be recorded on this invoice, or null when it can.
     */
    public static function problem(string $token, string $irn, string $invoiceNumber, ?string $sellerGstin): ?string
    {
        $data = self::read($token);

        if ($data === null) {
            return 'That is not the signed QR code the portal gives (a long text of three parts separated by dots). Copy it whole from the portal’s answer, or leave it blank.';
        }

        $named = [
            'IRN' => [strtolower((string) ($data['Irn'] ?? '')), strtolower($irn)],
            'invoice number' => [strtoupper((string) ($data['DocNo'] ?? '')), strtoupper($invoiceNumber)],
            'seller GSTIN' => [strtoupper((string) ($data['SellerGstin'] ?? '')), strtoupper((string) $sellerGstin)],
        ];

        foreach ($named as $what => [$inCode, $here]) {
            if ($inCode !== $here) {
                return 'That signed QR code is for another '.$what.' ('.($inCode === '' ? 'none' : $inCode).'), not this one.';
            }
        }

        return null;
    }
}

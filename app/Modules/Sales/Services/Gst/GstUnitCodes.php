<?php

namespace App\Modules\Sales\Services\Gst;

/**
 * The GST "unit quantity code" (UQC) the e-invoice and e-way bill want for each of our unit codes. A unit not in the list is sent as OTH (others), which the portals accept, and the file says so.
 */
final class GstUnitCodes
{
    /** @var array<string, string> our unit code (upper case) => UQC */
    private const MAP = [
        'NOS' => 'NOS', 'NO' => 'NOS', 'PCS' => 'PCS', 'PC' => 'PCS', 'UNT' => 'UNT', 'UNIT' => 'UNT',
        'KG' => 'KGS', 'KGS' => 'KGS', 'G' => 'GMS', 'GM' => 'GMS', 'GMS' => 'GMS', 'TON' => 'TON', 'MT' => 'MTS', 'MTS' => 'MTS', 'QTL' => 'QTL',
        'L' => 'LTR', 'LT' => 'LTR', 'LTR' => 'LTR', 'ML' => 'MLT', 'MLT' => 'MLT', 'KL' => 'KLR', 'KLR' => 'KLR',
        'M' => 'MTR', 'MTR' => 'MTR', 'CM' => 'CMS', 'CMS' => 'CMS', 'KM' => 'KME', 'KME' => 'KME', 'SQM' => 'SQM', 'SQF' => 'SQF', 'SQFT' => 'SQF', 'CBM' => 'CBM', 'YDS' => 'YDS',
        'BOX' => 'BOX', 'BAG' => 'BAG', 'BDL' => 'BDL', 'BUN' => 'BUN', 'BKL' => 'BKL', 'BTL' => 'BTL', 'CAN' => 'CAN', 'CTN' => 'CTN', 'DOZ' => 'DOZ', 'DRM' => 'DRM',
        'GRS' => 'GRS', 'PAC' => 'PAC', 'PKT' => 'PAC', 'PRS' => 'PRS', 'PAIR' => 'PRS', 'ROL' => 'ROL', 'ROLL' => 'ROL', 'SET' => 'SET', 'TBS' => 'TBS', 'TUB' => 'TUB', 'THD' => 'THD',
    ];

    public static function for(?string $unitCode): string
    {
        return self::MAP[strtoupper(trim((string) $unitCode))] ?? 'OTH';
    }
}

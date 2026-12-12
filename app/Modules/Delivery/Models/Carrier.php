<?php

namespace App\Modules\Delivery\Models;

use App\Modules\Delivery\Policies\CarrierPolicy;
use App\Modules\Shared\Models\TenantModel;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;

/**
 * Who takes goods to a customer: a courier (Blue Dart, DTDC…), a transporter (a truck, with an LR), a delivery platform (an aggregator that books couriers), our
 * own vehicle, or the customer collecting. A plain master (no approval). The tracking link, when set, is the carrier's own tracking page with `{number}` where the
 * tracking number goes — the system does not read that page, it only opens it.
 *
 * @property string $code
 * @property string $name
 * @property string $kind courier|transporter|platform|own_fleet|customer_pickup
 * @property string|null $tracking_url
 * @property string|null $phone
 * @property string|null $email
 * @property string $status active|inactive
 */
#[UsePolicy(CarrierPolicy::class)]
class Carrier extends TenantModel
{
    public const KINDS = [
        'courier' => 'Courier', 'transporter' => 'Transporter (truck, LR)', 'platform' => 'Delivery platform', 'own_fleet' => 'Our own vehicle', 'customer_pickup' => 'Customer collects',
    ];

    /** Kinds that hand the goods to someone else, who gives a tracking number (AWB, docket, LR). */
    public const TRACKED = ['courier', 'transporter', 'platform'];

    protected $fillable = ['code', 'name', 'kind', 'tracking_url', 'phone', 'email', 'remarks'];

    public function isTracked(): bool
    {
        return in_array($this->kind, self::TRACKED, true);
    }

    /** The carrier's own tracking page for a number, or null when the carrier has no tracking link (or there is no number). */
    public function trackingLink(?string $number): ?string
    {
        if ($this->tracking_url === null || $this->tracking_url === '' || $number === null || $number === '') {
            return null;
        }

        return str_replace('{number}', rawurlencode($number), $this->tracking_url);
    }
}

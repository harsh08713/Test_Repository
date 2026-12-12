<?php

namespace App\Modules\Delivery;

use App\Modules\Delivery\Models\Carrier;
use App\Modules\Delivery\Models\Shipment;
use App\Modules\Delivery\Models\ShipmentEvent;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/** Deliveries (DL1): carriers, shipments of invoices to customers, their journey step by step, our own staff's deliveries, and what they show the customer. */
class DeliveryServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Relation::enforceMorphMap([
            'carrier' => Carrier::class,
            'shipment' => Shipment::class,
            'shipment_event' => ShipmentEvent::class,
        ]);

        Route::middleware('web')->group(__DIR__.'/routes/web.php');
    }
}

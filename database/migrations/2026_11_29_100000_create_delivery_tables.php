<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Deliveries (DL1): how an invoice's goods travel to the customer's place, and where they are. A **carrier** is who takes them (a courier, a transporter, a
 * delivery platform, our own vehicle, or the customer collecting). A **shipment** is one consignment of an issued invoice: the ship-to address and contact copied
 * from the invoice, the carrier and its tracking number (AWB / docket / LR — never entered twice for the same carrier), packages, weight, freight, and the date
 * delivery was promised by. Its progress is **shipment_events**, append-only: dispatched → in transit → out for delivery → (failed attempt) → delivered,
 * returned or lost, each with when it happened, where, and — on delivery by our own staff — who received it and the phone's position at the customer's place.
 *
 * Nothing here moves stock (sales do not post stock: assumption 5).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('carriers', function (Blueprint $table) {
            $table->id();
            $table->masterColumns(withApproval: false);                                       // code, name, active/inactive
            $table->string('name', 120);
            $table->string('kind', 16);                                                       // courier | transporter | platform | own_fleet | customer_pickup
            $table->string('tracking_url', 500)->nullable();                                  // https address with {number}: opens the carrier's own tracking page
            $table->string('phone', 20)->nullable();
            $table->string('email', 150)->nullable();
        });

        Schema::create('shipments', function (Blueprint $table) {
            $table->id();
            $table->masterColumns(withCode: false, withApproval: false, withStatus: false);   // remarks = internal notes
            $table->locationColumn();                                                         // dispatched from (the invoice's branch)
            $table->string('shipment_number', 40);
            $table->foreignId('sales_invoice_id')->constrained('sales_invoices')->restrictOnDelete();
            $table->foreignId('customer_ledger_id')->constrained('ledgers')->restrictOnDelete();
            $table->string('customer_name', 200);
            // where it goes, copied from the invoice when booked (and corrected while booked)
            $table->string('contact_name', 150)->nullable();
            $table->string('contact_phone', 15)->nullable();
            $table->string('address_line1', 200);
            $table->string('address_line2', 200)->nullable();
            $table->string('city', 100);
            $table->string('pin_code', 6);
            $table->string('state_name', 100)->nullable();
            // how it goes
            $table->foreignId('carrier_id')->constrained('carriers')->restrictOnDelete();
            $table->string('tracking_number', 60)->nullable();                                // AWB / docket / LR
            $table->string('vehicle_number', 15)->nullable();
            $table->foreignId('driver_user_id')->nullable()->constrained('users')->nullOnDelete();   // our own delivery person, who records it on the phone
            $table->string('driver_name', 100)->nullable();
            $table->string('driver_phone', 15)->nullable();
            $table->unsignedSmallInteger('packages')->default(1);
            $table->decimal('weight_kg', 10, 3)->nullable();
            $table->amount('declared_value');
            $table->decimal('freight_amount', 15, 2)->nullable();                             // what the delivery costs us, when known
            $table->date('promised_by');                                                      // the delivery date the customer was given
            // where it stands (written only by ShipmentService, from the events)
            $table->string('status', 20)->default('booked');
            $table->dateTime('status_at');                                                    // when the latest step happened
            $table->dateTime('dispatched_at')->nullable();
            $table->dateTime('delivered_at')->nullable();
            $table->string('received_by', 150)->nullable();
            $table->decimal('delivery_latitude', 10, 7)->nullable();
            $table->decimal('delivery_longitude', 10, 7)->nullable();
            $table->unsignedInteger('delivery_accuracy_m')->nullable();
            $table->string('cancel_reason', 300)->nullable();
            // one live shipment per carrier and tracking number: a cancelled one, or one with no number yet, holds none
            $table->string('live_tracking', 80)->nullable()->virtualAs("CASE WHEN status = 'cancelled' OR tracking_number IS NULL OR deleted_at IS NOT NULL THEN NULL ELSE CONCAT(carrier_id, '|', tracking_number) END");

            $table->unique(['company_id', 'shipment_number']);
            $table->unique(['company_id', 'live_tracking'], 'shipments_live_tracking_unique');
            $table->index(['company_id', 'location_id', 'status']);
            $table->index(['company_id', 'tracking_number']);
            $table->index(['driver_user_id', 'status']);
        });

        Schema::create('shipment_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->foreignId('shipment_id')->constrained('shipments')->restrictOnDelete();
            $table->string('status', 20);
            $table->dateTime('occurred_at');                                                  // when it happened (may be earlier than it was written)
            $table->string('location', 150)->nullable();                                      // the hub, city or place
            $table->string('remarks', 300)->nullable();
            $table->string('received_by', 150)->nullable();
            $table->decimal('latitude', 10, 7)->nullable();                                   // the phone's position, when the app sent one
            $table->decimal('longitude', 10, 7)->nullable();
            $table->unsignedInteger('accuracy_m')->nullable();
            $table->string('source', 10);                                                     // screen | app
            $table->string('entry_key', 40)->nullable();                                      // one press counts once
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['shipment_id', 'entry_key']);
            $table->index(['shipment_id', 'occurred_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shipment_events');
        Schema::dropIfExists('shipments');
        Schema::dropIfExists('carriers');
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Installed base, upgrade offers and buyback (HC2, healthcare vertical).
 *
 * An **installed machine** is equipment at a customer's site — ours or another make — with its serial number, when it was installed, what the customer paid,
 * the warranty and the CMC / AMC cover. It is the list of old clients to approach for a new machine. An **upgrade offer** proposes new machines to one
 * customer (priced from the rate master, GST by place of supply) and, against it, a **buyback** of some of the customer's installed machines: each valued from
 * its age and condition (a suggestion; a higher value needs a reason), the total approved by value before the offer is sent. A machine is on at most one live
 * offer (`live_flag`, NULL once the offer is decided or the machine collected). When the customer accepts, the old machine is collected and marked bought back.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('installed_machines', function (Blueprint $table) {
            $table->id();
            $table->masterColumns(withCode: false, withApproval: false, withStatus: false);   // remarks; audit columns; soft deletes
            $table->locationColumn();                                                         // the branch that looks after it
            $table->foreignId('customer_ledger_id')->constrained('ledgers')->restrictOnDelete();
            $table->foreignId('item_id')->nullable()->constrained('items')->restrictOnDelete();   // ours, when it is one of our products
            $table->string('description', 200);
            $table->string('make', 80)->nullable();
            $table->string('model', 80)->nullable();
            $table->string('serial_no', 80)->nullable();
            $table->boolean('supplied_by_us')->default(false);
            $table->string('department', 120)->nullable();                                    // where it stands: OT 2, ICU, radiology
            $table->date('installed_on');
            $table->decimal('purchase_value', 15, 2)->nullable();                             // what the customer paid, when known (the base for a buyback)
            $table->date('warranty_until')->nullable();
            $table->string('cover_kind', 4)->default('none');                                 // none | amc | cmc
            $table->date('cover_until')->nullable();
            $table->string('state', 12)->default('in_use');                                   // in_use | not_working | bought_back | replaced | scrapped
            $table->date('retired_on')->nullable();
            $table->string('retired_note', 300)->nullable();
            // one machine per serial number of the same product (or make): a serial typed twice is the same machine
            $table->string('serial_key', 120)->nullable()->virtualAs("CASE WHEN serial_no IS NULL OR deleted_at IS NOT NULL THEN NULL ELSE CONCAT(COALESCE(item_id, CONCAT('m:', LOWER(COALESCE(make, '')))), '|', LOWER(serial_no)) END");

            $table->unique(['company_id', 'serial_key'], 'installed_machines_serial_unique');
            $table->index(['company_id', 'customer_ledger_id']);
            $table->index(['company_id', 'location_id', 'state']);
            $table->index(['company_id', 'warranty_until']);
            $table->index(['company_id', 'cover_until']);
        });

        Schema::create('upgrade_offers', function (Blueprint $table) {
            $table->id();
            $table->masterColumns(withCode: false, withStatus: false);                        // approval columns
            $table->locationColumn();
            $table->string('offer_number', 40);
            $table->foreignId('customer_ledger_id')->constrained('ledgers')->restrictOnDelete();
            $table->string('customer_name', 200);
            $table->foreignId('owner_id')->nullable()->constrained('users')->nullOnDelete();
            $table->date('offer_date');
            $table->date('valid_until');
            $table->char('place_of_supply', 2);
            $table->string('supply_type', 5)->default('intra');
            $table->text('terms')->nullable();
            $table->amount('taxable_value');
            $table->amount('tax_amount');
            $table->amount('grand_total');                                                    // the new machines with GST, to the rupee
            $table->amount('buyback_total');                                                  // what we pay for the old ones: what approval levels by amount read
            $table->amount('net_payable');                                                    // grand total less the buyback
            $table->string('stage', 10)->default('open');                                     // open | sent | accepted | declined | expired | cancelled
            $table->dateTime('sent_at')->nullable();
            $table->dateTime('answered_at')->nullable();
            $table->string('answer_note', 500)->nullable();
            $table->foreignId('lead_id')->nullable()->constrained('leads')->nullOnDelete();   // the enquiry made when it was accepted

            $table->unique(['company_id', 'offer_number']);
            $table->index(['company_id', 'location_id', 'stage']);
            $table->index(['company_id', 'customer_ledger_id']);
        });

        Schema::create('upgrade_offer_items', function (Blueprint $table) {
            $table->id();
            $table->masterColumns(withCode: false, withApproval: false, withStatus: false);
            $table->foreignId('upgrade_offer_id')->constrained('upgrade_offers')->restrictOnDelete();
            $table->unsignedSmallInteger('line_no');
            $table->foreignId('item_id')->constrained('items')->restrictOnDelete();
            $table->foreignId('unit_id')->constrained('units')->restrictOnDelete();
            $table->string('item_name', 200);
            $table->quantity('quantity');
            $table->decimal('list_rate', 15, 4);                                              // the rate master's, when the line was saved
            $table->decimal('rate', 15, 4);                                                   // offered: the list rate, or an audited override
            $table->string('rate_reason', 500)->nullable();
            $table->decimal('gst_rate', 5, 2);
            $table->amount('taxable');
            $table->amount('tax');
            $table->amount('total');

            $table->unique(['upgrade_offer_id', 'line_no'], 'upgrade_offer_items_line_unique');
        });

        Schema::create('upgrade_offer_buybacks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->foreignId('upgrade_offer_id')->constrained('upgrade_offers')->restrictOnDelete();
            $table->foreignId('installed_machine_id')->constrained('installed_machines')->restrictOnDelete();
            $table->unsignedSmallInteger('line_no');
            $table->string('description', 300);                                               // copied: what, make / model, serial, installed when
            $table->decimal('age_years', 4, 1);
            $table->string('condition', 4);                                                    // a | b | c | d | dead
            $table->decimal('suggested_value', 15, 2)->nullable();                            // BuybackValuer; null when nothing to value it from
            $table->decimal('buyback_value', 15, 2);
            $table->string('value_reason', 500)->nullable();                                   // needed above the suggestion (or with none)
            $table->date('picked_up_on')->nullable();
            $table->string('picked_up_note', 300)->nullable();
            $table->unsignedTinyInteger('live_flag')->nullable()->default(1);                  // 1 while the offer is live and the machine not collected
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['upgrade_offer_id', 'line_no'], 'upgrade_offer_buybacks_line_unique');
            $table->unique(['installed_machine_id', 'live_flag'], 'upgrade_offer_buybacks_live_unique');   // a machine on one live offer at most
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('upgrade_offer_buybacks');
        Schema::dropIfExists('upgrade_offer_items');
        Schema::dropIfExists('upgrade_offers');
        Schema::dropIfExists('installed_machines');
    }
};

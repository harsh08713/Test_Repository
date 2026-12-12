<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Requests for quotation (PQ2): Purchase asks several suppliers for prices on the same lines, records what each one quoted, compares them and chooses a
 * supplier per line; the choice makes the purchase orders (through PurchaseOrderService, so a requisition line is still never ordered beyond what is open).
 *
 * The facts of a decision are kept on the line when it is made (`awarded_rate`, the lowest valid price at that moment `lowest_rate`, the reason when they
 * differ), so the history does not move when a quotation later expires.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('rfqs', function (Blueprint $table) {
            $table->id();
            $table->masterColumns(withCode: false, withApproval: false, withStatus: false);   // remarks = internal notes; the state says where it stands
            $table->locationColumn();                                                         // the branch the goods are for (and the orders are made at)
            $table->string('rfq_number', 40);
            $table->date('rfq_date');
            $table->date('reply_by');                                                         // the date suppliers are asked to answer by
            $table->date('needed_by')->nullable();                                            // when the goods are wanted: a quoted lead time is compared with it
            $table->foreignId('purchase_requisition_id')->nullable()->constrained('purchase_requisitions')->restrictOnDelete();   // made from one requisition (lines may still link to others)
            $table->string('state', 12)->default('draft');                                    // draft | sent | awarded | cancelled
            $table->string('terms', 2000)->nullable();                                        // what the suppliers are told (delivery, payment, quality); printed on the request
            $table->dateTime('sent_at')->nullable();
            $table->foreignId('sent_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('awarded_at')->nullable();
            $table->foreignId('awarded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('cancelled_at')->nullable();
            $table->string('cancel_reason', 500)->nullable();

            $table->unique(['company_id', 'rfq_number']);
            $table->index(['company_id', 'location_id', 'state']);
        });

        Schema::create('rfq_suppliers', function (Blueprint $table) {
            $table->id();
            $table->masterColumns(withCode: false, withApproval: false, withStatus: false);   // remarks = what the supplier added to the quotation
            $table->foreignId('rfq_id')->constrained('rfqs')->restrictOnDelete();
            $table->foreignId('supplier_ledger_id')->constrained('ledgers')->restrictOnDelete();
            $table->string('supplier_name', 200);
            $table->string('state', 12)->default('invited');                                  // invited | quoted | declined
            $table->string('quote_reference', 60)->nullable();                                // the supplier's own quotation number
            $table->date('quote_date')->nullable();
            $table->date('valid_until')->nullable();                                          // an expired quotation can be seen but not chosen
            $table->string('payment_terms', 300)->nullable();
            $table->dateTime('recorded_at')->nullable();
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('decline_reason', 300)->nullable();
            $table->foreignId('purchase_order_id')->nullable()->constrained('purchase_orders')->restrictOnDelete();   // the order made from the choice

            $table->unique(['rfq_id', 'supplier_ledger_id'], 'rfq_suppliers_unique');      // each supplier asked once
            $table->unique('purchase_order_id', 'rfq_suppliers_order_unique');             // an order comes from one request only
        });

        Schema::create('rfq_items', function (Blueprint $table) {
            $table->id();
            $table->masterColumns(withCode: false, withApproval: false, withStatus: false);
            $table->foreignId('rfq_id')->constrained('rfqs')->restrictOnDelete();
            $table->unsignedSmallInteger('line_no');
            $table->foreignId('item_id')->constrained('items')->restrictOnDelete();
            $table->foreignId('unit_id')->constrained('units')->restrictOnDelete();
            $table->string('item_name', 200);
            $table->quantity('quantity');                                                     // in the line's unit: what the suppliers price
            $table->quantity('base_quantity');
            $table->foreignId('purchase_requisition_item_id')->nullable()->constrained('purchase_requisition_items')->restrictOnDelete();
            $table->string('notes', 300)->nullable();                                         // printed for the suppliers (a specification, a make)
            // the decision, written once when the request is awarded
            $table->foreignId('awarded_rfq_supplier_id')->nullable()->constrained('rfq_suppliers')->restrictOnDelete();
            $table->decimal('awarded_rate', 15, 4)->nullable();
            $table->decimal('lowest_rate', 15, 4)->nullable();                                // the lowest valid price quoted for the line at that moment
            $table->string('award_reason', 500)->nullable();                                  // required when the choice is not the lowest

            $table->unique(['rfq_id', 'line_no'], 'rfq_items_line_unique');
            $table->unique(['rfq_id', 'item_id'], 'rfq_items_item_unique');                // each item once on a request
            $table->index(['company_id', 'item_id']);
        });

        Schema::create('rfq_quote_lines', function (Blueprint $table) {
            $table->id();
            $table->masterColumns(withCode: false, withApproval: false, withStatus: false);   // remarks = the supplier's note on this line
            $table->foreignId('rfq_supplier_id')->constrained('rfq_suppliers')->restrictOnDelete();
            $table->foreignId('rfq_item_id')->constrained('rfq_items')->restrictOnDelete();
            $table->decimal('rate', 15, 4);                                                   // per unit of the line, before GST; a line not quoted has no row
            $table->unsignedSmallInteger('lead_time_days')->nullable();

            $table->unique(['rfq_supplier_id', 'rfq_item_id'], 'rfq_quote_lines_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rfq_quote_lines');
        Schema::dropIfExists('rfq_items');
        Schema::dropIfExists('rfq_suppliers');
        Schema::dropIfExists('rfqs');
    }
};

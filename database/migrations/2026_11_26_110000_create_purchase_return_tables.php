<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Purchase returns and debit notes (PR1): goods sent back to a supplier against one approved goods receipt — accepted goods out of stock, goods rejected at the
 * receipt (never in stock) only on the debit note — valued at the receipt's own cost. An approval document; approval posts the stock once (PurchaseReturnPoster).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('purchase_returns', function (Blueprint $table) {
            $table->id();
            $table->masterColumns(withCode: false, withStatus: false);   // approval columns; a return has no active/inactive status
            $table->locationColumn();
            $table->string('return_number', 40);
            $table->date('return_date');
            $table->foreignId('grn_id')->constrained('grns')->restrictOnDelete();
            $table->foreignId('purchase_order_id')->constrained('purchase_orders')->restrictOnDelete();
            $table->foreignId('supplier_ledger_id')->constrained('ledgers')->restrictOnDelete();
            $table->string('supplier_name', 200);
            $table->string('reason', 1000);
            $table->string('vehicle_no', 20)->nullable();
            $table->amount('total_value');                                // what is debited to the supplier, before GST (purchase orders carry none yet)
            $table->amount('stock_value');                                // of that, the accepted goods that leave stock (at the receipt's cost)
            $table->dateTime('posted_at')->nullable();
            $table->dateTime('post_attempted_at')->nullable();
            $table->string('post_error', 500)->nullable();

            $table->unique(['company_id', 'return_number']);
            $table->index(['company_id', 'grn_id']);
            $table->index(['company_id', 'supplier_ledger_id', 'return_date']);
        });

        Schema::create('purchase_return_items', function (Blueprint $table) {
            $table->id();
            $table->masterColumns(withCode: false, withApproval: false, withStatus: false);
            $table->foreignId('purchase_return_id')->constrained('purchase_returns')->restrictOnDelete();
            $table->foreignId('grn_item_id')->constrained('grn_items')->restrictOnDelete();
            $table->unsignedSmallInteger('line_no');
            $table->string('kind', 10);                                   // accepted (out of stock) | rejected (never in stock)
            $table->foreignId('item_id')->constrained('items')->restrictOnDelete();
            $table->foreignId('unit_id')->constrained('units')->restrictOnDelete();
            $table->string('item_name', 200);
            $table->quantity('quantity');                                 // in the receipt's unit
            $table->quantity('base_quantity');
            $table->decimal('unit_cost', 15, 4);                          // per base unit: the receipt line's own
            $table->amount('amount');
            $table->foreignId('batch_id')->nullable()->constrained('batches')->restrictOnDelete();
            $table->string('batch_no', 60)->nullable();

            $table->unique(['purchase_return_id', 'line_no']);
            $table->unique(['purchase_return_id', 'grn_item_id', 'kind']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('purchase_return_items');
        Schema::dropIfExists('purchase_returns');
    }
};

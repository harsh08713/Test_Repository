<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Purchase requisitions (PQ1): a department's request ("indent") for items to be bought for one branch by a date — an approval document. Once approved,
 * Purchase orders its lines: a purchase order line may name the requisition line it buys (`purchase_order_items.purchase_requisition_item_id`), and what has
 * been ordered is always worked out from those links (RequisitionFigures), never stored on the requisition.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('purchase_requisitions', function (Blueprint $table) {
            $table->id();
            $table->masterColumns(withCode: false, withStatus: false);   // approval columns; a requisition has no active/inactive status, its state says where it stands
            $table->locationColumn();                                     // the branch the goods are wanted at
            $table->string('requisition_number', 40);
            $table->date('requisition_date');
            $table->date('needed_by');
            $table->foreignId('department_id')->nullable()->constrained('departments')->restrictOnDelete();
            $table->string('purpose', 1000);
            $table->string('priority', 10)->default('normal');            // normal | urgent
            $table->string('source', 10)->default('manual');              // manual | reorder | plan — where the lines were first suggested
            $table->string('state', 12)->default('open');                 // open | closed (the rest is no longer wanted) | cancelled
            $table->amount('estimated_value');                            // lines with a known cost only; an approval level by amount reads it
            $table->unsignedSmallInteger('lines_without_cost')->default(0);
            $table->dateTime('closed_at')->nullable();
            $table->string('close_reason', 500)->nullable();
            $table->foreignId('closed_by')->nullable()->constrained('users')->nullOnDelete();

            $table->unique(['company_id', 'requisition_number']);
            $table->index(['company_id', 'location_id', 'state']);
            $table->index(['company_id', 'needed_by']);
        });

        Schema::create('purchase_requisition_items', function (Blueprint $table) {
            $table->id();
            $table->masterColumns(withCode: false, withApproval: false, withStatus: false);
            $table->foreignId('purchase_requisition_id')->constrained('purchase_requisitions')->restrictOnDelete();
            $table->unsignedSmallInteger('line_no');
            $table->foreignId('item_id')->constrained('items')->restrictOnDelete();
            $table->foreignId('unit_id')->constrained('units')->restrictOnDelete();
            $table->string('item_name', 200);
            $table->quantity('quantity');                                 // in the line's unit
            $table->quantity('base_quantity');                            // in the item's base unit: what ordering is measured against
            $table->decimal('estimated_rate', 15, 4)->nullable();         // per line unit, from CostResolver when the line was saved; null = no cost known (never zero)
            $table->decimal('estimated_amount', 15, 2)->nullable();
            $table->string('notes', 300)->nullable();

            $table->unique(['purchase_requisition_id', 'line_no'], 'pri_req_line_unique');
            $table->unique(['purchase_requisition_id', 'item_id'], 'pri_req_item_unique');       // each item once on a requisition
            $table->index(['company_id', 'item_id']);
        });

        Schema::table('purchase_order_items', function (Blueprint $table) {
            // the requisition line this order line buys (optional): ordered quantities are worked out from these links
            $table->foreignId('purchase_requisition_item_id')->nullable()->after('purchase_order_id')->constrained('purchase_requisition_items')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('purchase_order_items', function (Blueprint $table) {
            $table->dropConstrainedForeignId('purchase_requisition_item_id');
        });

        Schema::dropIfExists('purchase_requisition_items');
        Schema::dropIfExists('purchase_requisitions');
    }
};

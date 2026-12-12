<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A job work order: send material to an outside processor (the job worker, a supplier ledger) for a process (plating, machining, heat treatment…) and receive the processed item back.
        // The material stays the company's while it is away: it leaves our stock when it is sent and is followed here until it comes back processed, comes back unused, or is written off.
        Schema::create('job_work_orders', function (Blueprint $table) {
            $table->id();
            $table->masterColumns(withCode: false, withApproval: false, withStatus: false);
            $table->locationColumn();
            $table->string('order_number', 40);
            $table->date('order_date');
            $table->date('expected_date');
            $table->foreignId('supplier_ledger_id')->constrained('ledgers')->restrictOnDelete();
            $table->string('supplier_name', 200);
            $table->string('process', 120);
            $table->foreignId('output_item_id')->constrained('items')->restrictOnDelete();
            $table->string('output_item_name', 200);
            $table->decimal('expected_quantity', 15, 3);                  // processed units expected back, in the output item's base unit
            $table->decimal('rate', 15, 4)->default(0);                   // job charge per processed unit
            $table->string('state', 12)->default('draft');                // draft | sent | completed | cancelled
            $table->dateTime('sent_at')->nullable();
            $table->dateTime('completed_at')->nullable();
            $table->string('completion_note', 500)->nullable();
            $table->dateTime('cancelled_at')->nullable();
            $table->string('cancel_reason', 500)->nullable();

            $table->unique(['company_id', 'order_number']);
            $table->index(['company_id', 'state', 'order_date']);
            $table->index('supplier_ledger_id');
        });

        // What is sent, per item. `per_output` is how much of it one processed unit takes (planned ÷ expected), fixed when the order is saved: it is what a receipt consumes.
        Schema::create('job_work_lines', function (Blueprint $table) {
            $table->id();
            $table->masterColumns(withCode: false, withApproval: false, withStatus: false);
            $table->foreignId('job_work_order_id')->constrained('job_work_orders')->restrictOnDelete();
            $table->unsignedSmallInteger('line_no');
            $table->foreignId('item_id')->constrained('items')->restrictOnDelete();
            $table->string('item_name', 200);
            $table->decimal('planned_quantity', 15, 3);                   // base units to send
            $table->decimal('per_output', 15, 6);                         // base units of this input in one processed unit

            $table->unique(['job_work_order_id', 'line_no']);
            $table->unique(['job_work_order_id', 'item_id']);
        });

        // A dispatch (material sent, on a delivery challan) or a receipt (processed units back, rejects, material returned unused, material lost at the job worker). Append-only evidence:
        // a mistake is a stock correction and a note, never an edit. `entry_key` makes a double click or a retried request one entry.
        Schema::create('job_work_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->foreignId('job_work_order_id')->constrained('job_work_orders')->restrictOnDelete();
            $table->string('kind', 10);                                   // dispatch | receipt
            $table->string('challan_no', 60)->nullable();                 // a dispatch: the delivery challan the goods travel on
            $table->string('document_no', 60)->nullable();                // a receipt: the job worker's own challan or invoice
            $table->decimal('good_quantity', 15, 3)->default(0);          // a receipt: processed units accepted into stock
            $table->decimal('rejected_quantity', 15, 3)->default(0);      // a receipt: processed units rejected (their material is consumed, nothing goes into stock)
            $table->string('reject_reason', 300)->nullable();
            $table->foreignId('batch_id')->nullable()->constrained('batches')->restrictOnDelete();   // the batch the good units went into
            $table->decimal('unit_cost', 15, 4)->default(0);              // what a good unit was received at: material consumed plus the job charge
            $table->decimal('charge_amount', 15, 2)->default(0);          // the job charge of this receipt (rate × good units)
            $table->string('entry_key', 40);
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('recorded_at');
            $table->timestamps();

            $table->unique(['job_work_order_id', 'entry_key']);
            $table->index(['company_id', 'kind', 'recorded_at']);
        });

        // Per input line of an entry: what was sent (on a dispatch), returned unused or lost (on a receipt), with the value it carried. Append-only.
        Schema::create('job_work_entry_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->foreignId('job_work_entry_id')->constrained('job_work_entries')->restrictOnDelete();
            $table->foreignId('job_work_line_id')->constrained('job_work_lines')->restrictOnDelete();
            $table->foreignId('item_id')->constrained('items')->restrictOnDelete();
            $table->foreignId('batch_id')->nullable()->constrained('batches')->restrictOnDelete();
            $table->string('movement', 10);                               // sent | returned | wasted
            $table->decimal('quantity', 15, 3);
            $table->decimal('value', 15, 2)->default(0);                  // sent: what left stock; returned: what came back; wasted: what was lost (at the line's average)
            $table->timestamps();

            $table->unique(['job_work_entry_id', 'job_work_line_id', 'movement'], 'job_work_entry_line_once');
        });

        DB::statement("ALTER TABLE job_work_orders ADD CONSTRAINT job_work_orders_valid CHECK (state IN ('draft', 'sent', 'completed', 'cancelled') AND expected_quantity > 0 AND rate >= 0)");
        DB::statement('ALTER TABLE job_work_lines ADD CONSTRAINT job_work_lines_valid CHECK (planned_quantity > 0 AND per_output > 0)');
        DB::statement("ALTER TABLE job_work_entries ADD CONSTRAINT job_work_entries_valid CHECK (kind IN ('dispatch', 'receipt') AND good_quantity >= 0 AND rejected_quantity >= 0 AND unit_cost >= 0 AND charge_amount >= 0)");
        DB::statement("ALTER TABLE job_work_entry_lines ADD CONSTRAINT job_work_entry_lines_valid CHECK (movement IN ('sent', 'returned', 'wasted') AND quantity > 0 AND value >= 0)");
    }

    public function down(): void
    {
        Schema::dropIfExists('job_work_entry_lines');
        Schema::dropIfExists('job_work_entries');
        Schema::dropIfExists('job_work_lines');
        Schema::dropIfExists('job_work_orders');
    }
};

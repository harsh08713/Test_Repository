<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Stock counts (physical inventory and cycle counting, I1): a count takes a snapshot of the book stock of a branch, people record what they find,
 * the difference goes to approval and is posted to the stock ledger once (StockCountPoster). See docs/stock-counts.md.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stock_counts', function (Blueprint $table) {
            $table->id();
            $table->masterColumns(withCode: false, withStatus: false);
            $table->locationColumn();
            $table->string('count_number', 40);
            $table->date('count_date');
            $table->string('scope', 10);                              // all | group | cycle | chosen
            $table->foreignId('item_group_id')->nullable()->constrained('item_groups')->restrictOnDelete();
            $table->unsignedSmallInteger('cycle_days')->nullable();   // cycle: items not counted at this branch for this many days
            $table->boolean('blind')->default(true);                  // book quantities hidden while counting
            $table->string('stage', 10)->default('counting');         // counting | review
            $table->string('state', 10)->default('open');             // open | cancelled
            $table->dateTime('snapshot_at');
            $table->dateTime('counting_finished_at')->nullable();
            $table->dateTime('posted_at')->nullable();                 // the difference is in the stock ledger (claimed once)
            $table->dateTime('post_attempted_at')->nullable();
            $table->string('post_error', 500)->nullable();
            $table->dateTime('cancelled_at')->nullable();
            $table->string('cancel_reason', 500)->nullable();

            $table->unique(['company_id', 'count_number']);
            $table->index(['company_id', 'approval_status', 'count_date']);
            $table->index(['location_id', 'state']);
        });

        Schema::create('stock_count_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->foreignId('stock_count_id')->constrained('stock_counts')->restrictOnDelete();
            $table->foreignId('location_id')->constrained('locations')->restrictOnDelete();
            $table->foreignId('item_id')->constrained('items')->restrictOnDelete();
            $table->foreignId('batch_id')->nullable()->constrained('batches')->restrictOnDelete();
            $table->unsignedBigInteger('batch_key')->default(0);      // the batch id, or 0: the stock pool, as in stock_balances
            $table->string('item_code', 60)->nullable();
            $table->string('item_name', 200);
            $table->string('batch_no', 60)->nullable();
            $table->string('unit_code', 20)->nullable();              // the item's base unit: everything here is in it
            $table->decimal('book_quantity', 15, 3);                  // on hand in the books when the line was made
            $table->dateTime('book_taken_at');
            $table->decimal('unit_cost', 18, 4)->nullable();          // the pool's average then, else the standard cost, else typed; null = none known
            $table->decimal('counted_quantity', 15, 3)->nullable();   // null = not counted yet
            $table->decimal('first_counted_quantity', 15, 3)->nullable();   // what the first count said, when the line was counted again
            $table->foreignId('counted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('counted_at')->nullable();
            $table->string('recount_note', 500)->nullable();
            $table->boolean('added')->default(false);                 // found on the floor: not in the snapshot
            $table->unsignedTinyInteger('open_flag')->nullable()->default(1);   // 1 while the count is open; NULL once posted or cancelled
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['stock_count_id', 'item_id', 'batch_key'], 'stock_count_line_once');
            // A stock pool is on at most one open count: two would each post their difference and count it twice. NULLs never collide.
            $table->unique(['company_id', 'location_id', 'item_id', 'batch_key', 'open_flag'], 'stock_count_line_open');
            $table->index(['company_id', 'location_id', 'item_id']);
        });

        DB::statement("ALTER TABLE stock_counts ADD CONSTRAINT stock_counts_valid CHECK (scope IN ('all', 'group', 'cycle', 'chosen') AND stage IN ('counting', 'review') AND state IN ('open', 'cancelled'))");
        DB::statement('ALTER TABLE stock_count_lines ADD CONSTRAINT stock_count_lines_valid CHECK (book_quantity >= 0 AND (counted_quantity IS NULL OR counted_quantity >= 0) AND (unit_cost IS NULL OR unit_cost >= 0) AND (open_flag IS NULL OR open_flag = 1))');
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_count_lines');
        Schema::dropIfExists('stock_counts');
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // M0: which records an import made, so they can be sent for approval (and approved) together as one batch.
        // Append-only: a row says "this import created that record"; it is never changed or removed.
        Schema::create('import_batch_records', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('import_batch_id')->constrained('import_batches')->cascadeOnDelete();
            $table->string('record_type', 40);                      // morph alias: ledger | item | rate
            $table->unsignedBigInteger('record_id');
            $table->unsignedInteger('row_number');                 // the spreadsheet row it came from
            $table->dateTime('created_at');

            // explicit short names: the generated ones are longer than MariaDB's 64 characters
            $table->unique(['import_batch_id', 'record_type', 'record_id'], 'ibr_batch_record_unique');
            $table->index(['record_type', 'record_id'], 'ibr_record_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('import_batch_records');
    }
};

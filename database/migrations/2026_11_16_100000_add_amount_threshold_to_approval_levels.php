<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Value-based approval: a level that has an `amount_from` applies only to a document worth at least that much (before it, the level is skipped). NULL = the level always applies,
        // which is every level that existed before this column, so nothing already configured changes.
        Schema::table('approval_levels', function (Blueprint $table) {
            $table->decimal('amount_from', 15, 2)->nullable()->after('due_hours');
        });
    }

    public function down(): void
    {
        Schema::table('approval_levels', function (Blueprint $table) {
            $table->dropColumn('amount_from');
        });
    }
};

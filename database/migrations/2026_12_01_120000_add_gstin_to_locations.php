<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A0 — a GST registration per branch. GST is registered per state, so a branch in another state than the company's GSTIN supplies under its own GSTIN
 * (GstRegistrations decides which one applies). Nullable: a branch in the company's own state keeps using the company's GSTIN, as before.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('locations', function (Blueprint $table) {
            $table->string('gstin', 15)->nullable()->after('state_code');
            $table->index(['company_id', 'gstin']);
        });
    }

    public function down(): void
    {
        Schema::table('locations', function (Blueprint $table) {
            $table->dropIndex(['company_id', 'gstin']);
            $table->dropColumn('gstin');
        });
    }
};

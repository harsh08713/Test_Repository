<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A3a — sales posted to the books automatically.
 *
 *  - `posting_setups`: one row per company — the day from which approved sales post themselves (null = automatic posting is off). Invoices dated before it
 *    stay out (they were journalled by hand, or belong to the old books).
 *  - `posting_rules`: which account each automatic entry uses — sales, sales returns, output CGST / SGST / IGST, round-off — for the company, and for sales
 *    and sales returns also for one item group or one item (the item wins over its nearest group, which wins over the company's default). A company holds
 *    one rule of a kind per item / item group / default (a virtual key).
 *  - four columns on `vouchers`: a voucher is `manual` (entered by a person, approved by another) or `automatic` (made from an approved document); an
 *    automatic voucher names its source (`sales_invoice` / `sales_return` + id) and what of it it posts (`post`, or `cancel` for the reversal of a cancelled
 *    invoice) — unique, so a source is posted once however many callers race.
 *
 * Additive only: existing vouchers are `manual` and have no source.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('posting_setups', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->unique()->constrained('companies')->restrictOnDelete();
            $table->date('auto_post_from')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('posting_rules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->string('rule', 20);   // sales | sales_return | output_cgst | output_sgst | output_igst | round_off
            $table->foreignId('item_id')->nullable()->constrained('items')->restrictOnDelete();
            $table->foreignId('item_group_id')->nullable()->constrained('item_groups')->restrictOnDelete();
            $table->foreignId('ledger_id')->constrained('ledgers')->restrictOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            // one rule of a kind per company and scope: the default (0:0), an item group (0:g) or an item (i:0)
            $table->string('scope_key', 50)->virtualAs("CONCAT(COALESCE(`item_id`, 0), ':', COALESCE(`item_group_id`, 0))");
            $table->unique(['company_id', 'rule', 'scope_key']);
            $table->index(['company_id', 'rule']);
        });

        Schema::table('vouchers', function (Blueprint $table) {
            $table->string('origin', 10)->default('manual')->after('voucher_type');   // manual | automatic
            $table->string('source_type', 40)->nullable()->after('origin');            // morph alias: sales_invoice | sales_return
            $table->unsignedBigInteger('source_id')->nullable()->after('source_type');
            $table->string('source_event', 10)->nullable()->after('source_id');         // post | cancel

            $table->unique(['source_type', 'source_id', 'source_event']);
            $table->index(['company_id', 'origin']);
        });
    }

    public function down(): void
    {
        Schema::table('vouchers', function (Blueprint $table) {
            $table->dropUnique(['source_type', 'source_id', 'source_event']);
            $table->dropIndex(['company_id', 'origin']);
            $table->dropColumn(['origin', 'source_type', 'source_id', 'source_event']);
        });

        Schema::dropIfExists('posting_rules');
        Schema::dropIfExists('posting_setups');
    }
};

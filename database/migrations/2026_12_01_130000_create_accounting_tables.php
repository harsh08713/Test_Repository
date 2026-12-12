<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A1 — the books of account (double entry), posting to the existing ledgers (`ledgers` under `account_groups`): no second account master.
 *
 *  - `financial_years`: the years the books are open for; the first one's start is where the books begin (opening balances are dated there).
 *  - `vouchers` + `voucher_lines`: payment, receipt, contra, journal and opening-balance vouchers — approval documents; a line is a debit **or** a credit.
 *  - `ledger_entries`: **the books** — written only when an approved voucher is posted (VoucherPoster), once per voucher line, never changed or removed.
 *  - `book_locks`: "nothing dated on or before this day", for the company or one branch — append-only, the newest row of each scope is in force.
 *  - `ledger_freezes`: "nothing may be posted to this ledger" — append-only, the newest row of each ledger is in force.
 *
 * Additive only: no existing table changes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('financial_years', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->string('label', 9);                                   // 2026-27
            $table->date('starts_on');
            $table->date('ends_on');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['company_id', 'starts_on']);
            $table->unique(['company_id', 'label']);
        });

        Schema::create('vouchers', function (Blueprint $table) {
            $table->id();
            $table->masterColumns(withCode: false, withStatus: false);  // approval columns; a voucher's own state is draft → approved → posted (or cancelled)
            $table->locationColumn();
            $table->string('voucher_type', 12);                           // payment | receipt | contra | journal | opening
            $table->string('voucher_number', 40);
            $table->date('voucher_date');
            $table->foreignId('financial_year_id')->constrained('financial_years')->restrictOnDelete();
            $table->foreignId('head_ledger_id')->nullable()->constrained('ledgers')->restrictOnDelete();   // the cash / bank account of a payment, receipt or contra
            $table->string('reference_no', 60)->nullable();               // cheque number, UTR, bill number
            $table->date('reference_date')->nullable();
            $table->string('narration', 1000)->nullable();
            $table->amount('total_amount');                               // the debits (= the credits)
            $table->foreignId('reverses_voucher_id')->nullable()->constrained('vouchers')->restrictOnDelete();
            $table->dateTime('reversed_at')->nullable();                  // set on the original when its reversal is posted
            $table->foreignId('reversed_by_voucher_id')->nullable()->constrained('vouchers')->restrictOnDelete();
            $table->dateTime('cancelled_at')->nullable();                 // a draft given up: kept with its number, never posted
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('cancel_reason', 500)->nullable();
            $table->dateTime('posted_at')->nullable();
            $table->dateTime('post_attempted_at')->nullable();
            $table->string('post_error', 500)->nullable();

            // At most one live reversal of a voucher: a cancelled draft of a reversal frees the original for another.
            $table->unsignedBigInteger('live_reversal')->nullable()->virtualAs('CASE WHEN `cancelled_at` IS NULL THEN `reverses_voucher_id` ELSE NULL END');

            $table->unique(['company_id', 'voucher_number']);
            $table->unique('live_reversal');
            $table->index(['company_id', 'voucher_date']);
            $table->index(['company_id', 'voucher_type', 'approval_status']);
        });

        Schema::create('voucher_lines', function (Blueprint $table) {
            $table->id();
            $table->masterColumns(withCode: false, withApproval: false, withStatus: false);
            $table->foreignId('voucher_id')->constrained('vouchers')->restrictOnDelete();
            $table->unsignedSmallInteger('line_no');
            $table->foreignId('ledger_id')->constrained('ledgers')->restrictOnDelete();
            $table->foreignId('cost_center_id')->nullable()->constrained('cost_centers')->restrictOnDelete();
            $table->amount('debit');
            $table->amount('credit');
            $table->string('narration', 300)->nullable();

            $table->unique(['voucher_id', 'line_no']);
            $table->index(['company_id', 'ledger_id']);
        });

        Schema::create('ledger_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->foreignId('location_id')->constrained('locations')->restrictOnDelete();
            $table->foreignId('financial_year_id')->constrained('financial_years')->restrictOnDelete();
            $table->foreignId('voucher_id')->constrained('vouchers')->restrictOnDelete();
            $table->foreignId('voucher_line_id')->constrained('voucher_lines')->restrictOnDelete();
            $table->string('voucher_type', 12);
            $table->string('voucher_number', 40);
            $table->date('entry_date');
            $table->boolean('is_opening')->default(false);
            $table->foreignId('ledger_id')->constrained('ledgers')->restrictOnDelete();
            $table->foreignId('cost_center_id')->nullable()->constrained('cost_centers')->restrictOnDelete();
            $table->amount('debit');
            $table->amount('credit');
            $table->string('narration', 1000)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();

            // A voucher line reaches the books once, whoever posts it and however often.
            $table->unique('voucher_line_id');
            $table->index(['company_id', 'ledger_id', 'entry_date']);
            $table->index(['company_id', 'entry_date', 'id']);
            $table->index(['company_id', 'location_id', 'entry_date']);
        });

        Schema::create('book_locks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->foreignId('location_id')->nullable()->constrained('locations')->restrictOnDelete();   // null = every branch
            $table->date('locked_through')->nullable();                   // null = unlocked from here on
            $table->string('reason', 500);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['company_id', 'location_id', 'id']);
        });

        Schema::create('ledger_freezes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->foreignId('ledger_id')->constrained('ledgers')->restrictOnDelete();
            $table->boolean('frozen');
            $table->string('reason', 500);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['company_id', 'ledger_id', 'id']);
        });

        // A line is a debit or a credit, never both, never neither, never negative — a database fact, not only a form rule.
        foreach (['voucher_lines', 'ledger_entries'] as $name) {
            DB::statement("ALTER TABLE `{$name}` ADD CONSTRAINT `{$name}_one_side` CHECK ((`debit` > 0 AND `credit` = 0) OR (`credit` > 0 AND `debit` = 0))");
        }
    }

    public function down(): void
    {
        foreach (['ledger_freezes', 'book_locks', 'ledger_entries', 'voucher_lines', 'vouchers', 'financial_years'] as $name) {
            Schema::dropIfExists($name);
        }
    }
};

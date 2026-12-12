<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A2 — receivables and payables, bill by bill.
 *
 *  - `bills`: an amount due — from a customer (receivable: an issued sales invoice, or a bill entered on a voucher line) or to a supplier (payable: a bill
 *    entered on a voucher line, typically a purchase booked by journal, or an opening bill). Made only by BillBook, once per invoice / voucher line.
 *  - `bill_allocations`: money set against a bill — from a posted voucher line (a receipt, a payment, a journal) or an approved sales return (credit note).
 *    Append-only: a settlement is undone by a row with the negative amount that points at it, never by changing or deleting it.
 *  - `voucher_line_bills` + three columns on `voucher_lines`: what a voucher line says about bills while it is a draft or waits for approval (a new bill, or
 *    named bills to settle, or oldest first, or on account). Part of what the approver signs; turned into bills and allocations when the voucher is posted.
 *  - `collection_letters`: each statement of overdue bills made for, or e-mailed to, a customer (what it said is kept with it).
 *
 * Additive only: three nullable columns on `voucher_lines`, nothing else changes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bills', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->locationColumn();
            $table->foreignId('ledger_id')->constrained('ledgers')->restrictOnDelete();       // the customer or supplier
            $table->string('side', 10);                                                         // receivable | payable
            $table->string('bill_number', 60);
            $table->date('bill_date');
            $table->date('due_date');
            $table->amount('amount');
            $table->foreignId('sales_invoice_id')->nullable()->constrained('sales_invoices')->restrictOnDelete();
            $table->foreignId('voucher_line_id')->nullable()->constrained('voucher_lines')->restrictOnDelete();
            $table->foreignId('salesperson_id')->nullable()->constrained('users')->nullOnDelete();   // the invoice's salesperson, for collections
            $table->boolean('is_opening')->default(false);
            $table->dateTime('cancelled_at')->nullable();
            $table->string('cancel_reason', 500)->nullable();
            $table->dateTime('overdue_notified_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            // one bill per invoice and per voucher line; one live bill of a number per party and side (a cancelled one frees its number)
            $table->unique('sales_invoice_id');
            $table->unique('voucher_line_id');
            $table->string('live_ref', 120)->nullable()->virtualAs("CASE WHEN `cancelled_at` IS NULL THEN CONCAT(`ledger_id`, '|', `side`, '|', `bill_number`) ELSE NULL END");
            $table->unique('live_ref');
            $table->index(['company_id', 'side', 'ledger_id']);
            $table->index(['company_id', 'side', 'due_date']);
        });

        Schema::create('bill_allocations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->foreignId('bill_id')->constrained('bills')->restrictOnDelete();
            $table->foreignId('voucher_line_id')->nullable()->constrained('voucher_lines')->restrictOnDelete();
            $table->foreignId('sales_return_id')->nullable()->constrained('sales_returns')->restrictOnDelete();
            $table->decimal('amount', 15, 2);                                                   // negative only on a row that undoes another
            $table->date('allocated_on');
            $table->string('kind', 12);                                                         // named | oldest | settled | credit_note | undone
            $table->foreignId('undoes_id')->nullable()->constrained('bill_allocations')->restrictOnDelete();
            $table->string('entry_key', 80);
            $table->string('reason', 500)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();

            $table->unique(['company_id', 'entry_key']);
            $table->unique('undoes_id');                                                        // an allocation is undone at most once
            $table->index(['bill_id', 'allocated_on']);
            $table->index('voucher_line_id');
            $table->index('sales_return_id');
        });

        Schema::table('voucher_lines', function (Blueprint $table) {
            $table->string('bill_mode', 12)->nullable()->after('narration');                    // new | named | oldest | on_account; null = not bill by bill
            $table->string('bill_reference', 60)->nullable()->after('bill_mode');
            $table->date('bill_date')->nullable()->after('bill_reference');
            $table->date('bill_due_date')->nullable()->after('bill_date');
        });

        Schema::create('voucher_line_bills', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->foreignId('voucher_line_id')->constrained('voucher_lines')->cascadeOnDelete();   // a draft's lines are replaced outright
            $table->foreignId('bill_id')->constrained('bills')->restrictOnDelete();
            $table->amount('amount');

            $table->unique(['voucher_line_id', 'bill_id']);
            $table->index('bill_id');
        });

        Schema::create('collection_letters', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->foreignId('ledger_id')->constrained('ledgers')->restrictOnDelete();
            $table->string('channel', 10);                                                      // pdf | email
            $table->string('sent_to', 190)->nullable();
            $table->date('as_on');
            $table->amount('outstanding');
            $table->amount('overdue');
            $table->json('bills');                                                              // what the letter listed, as it was
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['company_id', 'ledger_id', 'id']);
        });

        DB::statement('ALTER TABLE `bills` ADD CONSTRAINT `bills_positive` CHECK (`amount` > 0)');
        DB::statement("ALTER TABLE `bills` ADD CONSTRAINT `bills_side` CHECK (`side` IN ('receivable', 'payable'))");
        DB::statement('ALTER TABLE `bill_allocations` ADD CONSTRAINT `bill_allocations_one_source` CHECK ((`voucher_line_id` IS NULL) <> (`sales_return_id` IS NULL))');
        DB::statement('ALTER TABLE `bill_allocations` ADD CONSTRAINT `bill_allocations_signed` CHECK ((`amount` > 0 AND `undoes_id` IS NULL) OR (`amount` < 0 AND `undoes_id` IS NOT NULL))');
        DB::statement('ALTER TABLE `voucher_line_bills` ADD CONSTRAINT `voucher_line_bills_positive` CHECK (`amount` > 0)');
    }

    public function down(): void
    {
        foreach (['collection_letters', 'voucher_line_bills', 'bill_allocations', 'bills'] as $name) {
            Schema::dropIfExists($name);
        }

        Schema::table('voucher_lines', function (Blueprint $table) {
            $table->dropColumn(['bill_mode', 'bill_reference', 'bill_date', 'bill_due_date']);
        });
    }
};

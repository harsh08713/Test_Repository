<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The GST e-invoice and e-way bill of a sales invoice: the file made for the government portal (kept exactly as it was handed over) and what the portal answered — the IRN and
        // acknowledgement of an e-invoice, the number and validity of an e-way bill — typed back by the person who uploaded it. One live document of each kind per invoice
        // (`live_key`: NULL once cancelled, so a cancelled one frees the invoice for a new one).
        Schema::create('gst_documents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->locationColumn();
            $table->foreignId('sales_invoice_id')->constrained('sales_invoices')->restrictOnDelete();
            $table->string('kind', 10);                                    // einvoice | ewaybill
            $table->string('state', 12)->default('prepared');             // prepared | registered | cancelled
            $table->longText('payload');                                   // the JSON file, exactly as it was made
            $table->char('payload_hash', 64);
            $table->foreignId('prepared_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('prepared_at');

            $table->char('irn', 64)->nullable();                           // e-invoice: the Invoice Reference Number
            $table->string('ack_no', 20)->nullable();
            $table->dateTime('ack_date')->nullable();
            $table->text('signed_qr')->nullable();                         // e-invoice: the portal's signed QR code (a JWT), printed on the invoice as a QR code
            $table->string('ewb_no', 12)->nullable();                      // e-way bill number
            $table->dateTime('ewb_date')->nullable();
            $table->dateTime('valid_until')->nullable();
            $table->foreignId('registered_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('registered_at')->nullable();

            $table->string('cancel_reason', 300)->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('cancelled_at')->nullable();
            $table->timestamps();

            $table->string('live_key', 40)->virtualAs("CASE WHEN state = 'cancelled' THEN NULL ELSE CONCAT(sales_invoice_id, ':', kind) END");
            $table->unique('live_key', 'gst_documents_one_live');
            $table->index(['company_id', 'kind', 'state']);
        });

        DB::statement("ALTER TABLE gst_documents ADD CONSTRAINT gst_documents_valid CHECK (kind IN ('einvoice', 'ewaybill') AND state IN ('prepared', 'registered', 'cancelled'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('gst_documents');
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A document kept on a record (a ledger, an item, a purchase order…): a title, a kind, an optional "valid until" for a certificate or licence, and its versions. Who may see it is
        // decided by the record it is on, never by the document. Removing one hides it (with a reason) and keeps its files; nothing is deleted.
        Schema::create('documents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->string('subject_type', 40);                            // morph alias of the record it is on
            $table->unsignedBigInteger('subject_id');
            $table->string('category', 20);
            $table->string('title', 150);
            $table->date('valid_until')->nullable();
            $table->unsignedSmallInteger('version_count')->default(0);    // the newest version's number
            $table->dateTime('expiry_notified_at')->nullable();           // the expiry reminder, claimed once per "valid until"
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('removed_at')->nullable();
            $table->foreignId('removed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('remove_reason', 300)->nullable();
            $table->timestamps();

            $table->index(['company_id', 'subject_type', 'subject_id']);
            $table->index(['company_id', 'valid_until']);
        });

        // Each upload of a document is a version: append-only, never changed, never deleted. The file is on the private disk; its SHA-256 says it is the same file later.
        Schema::create('document_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->foreignId('document_id')->constrained('documents')->restrictOnDelete();
            $table->unsignedSmallInteger('version');
            $table->string('name', 160);                                   // the file name as uploaded, made safe
            $table->string('path', 255);
            $table->string('mime', 120);
            $table->unsignedInteger('size');
            $table->char('sha256', 64);
            $table->string('scan_status', 12)->default('not_scanned');       // clean | not_scanned (an infected file is never kept)
            $table->string('note', 300)->nullable();
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('created_at');

            $table->unique(['document_id', 'version']);
        });

        DB::statement('ALTER TABLE document_versions ADD CONSTRAINT document_versions_positive CHECK (version >= 1 AND size >= 0)');
    }

    public function down(): void
    {
        Schema::dropIfExists('document_versions');
        Schema::dropIfExists('documents');
    }
};

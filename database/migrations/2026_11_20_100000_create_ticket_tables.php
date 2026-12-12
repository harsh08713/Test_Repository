<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // What a support ticket is about (complaint, installation, warranty…): a plain master per company, with the priority a new ticket of the kind starts at.
        Schema::create('ticket_categories', function (Blueprint $table) {
            $table->id();
            $table->masterColumns(withApproval: false);
            $table->string('name');
            $table->string('default_priority', 8)->default('normal');      // low | normal | high | urgent
        });

        // A customer's support ticket (brief §6.10), numbered per branch. The customer is an approved customer ledger, copied (name, contact) when the ticket is raised; the order,
        // invoice or lead it is about are links checked against that customer. Its state moves only through TicketService, every move in ticket_state_history.
        Schema::create('tickets', function (Blueprint $table) {
            $table->id();
            $table->masterColumns(withCode: false, withApproval: false, withStatus: false);   // a ticket has a state of its own
            $table->locationColumn();
            $table->string('ticket_number', 40);
            $table->foreignId('customer_ledger_id')->constrained('ledgers')->restrictOnDelete();
            $table->string('party_name', 200);
            $table->string('contact_name', 150)->nullable();
            $table->string('contact_phone', 20)->nullable();
            $table->string('contact_email', 150)->nullable();
            $table->foreignId('category_id')->constrained('ticket_categories')->restrictOnDelete();
            $table->string('priority', 8)->default('normal');              // low | normal | high | urgent
            $table->string('state', 20)->default('open');                  // open | in_progress | waiting_customer | resolved | closed | cancelled
            $table->string('subject', 200);
            $table->text('description');
            $table->foreignId('owner_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('sales_order_id')->nullable()->constrained('sales_orders')->restrictOnDelete();
            $table->foreignId('sales_invoice_id')->nullable()->constrained('sales_invoices')->restrictOnDelete();
            $table->foreignId('lead_id')->nullable()->constrained('leads')->restrictOnDelete();
            $table->dateTime('first_responded_at')->nullable();             // the first reply to the customer
            $table->dateTime('reopened_at')->nullable();                    // the last time it was opened again after being resolved
            $table->dateTime('resolved_at')->nullable();
            $table->foreignId('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('resolution')->nullable();
            $table->dateTime('closed_at')->nullable();
            $table->string('cancel_reason', 300)->nullable();

            $table->unique(['company_id', 'ticket_number']);
            $table->index(['company_id', 'state', 'priority']);
            $table->index(['company_id', 'customer_ledger_id']);
            $table->index(['company_id', 'owner_id', 'state']);
        });

        DB::statement("ALTER TABLE tickets ADD CONSTRAINT tickets_valid CHECK (priority IN ('low', 'normal', 'high', 'urgent') AND state IN ('open', 'in_progress', 'waiting_customer', 'resolved', 'closed', 'cancelled'))");

        // What was said on a ticket: a reply meant for the customer, or an internal note the customer never sees. Append-only.
        Schema::create('ticket_notes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->foreignId('ticket_id')->constrained('tickets')->restrictOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('visibility', 10);                               // customer | internal
            $table->text('body');
            $table->dateTime('created_at');

            $table->index(['ticket_id', 'created_at']);
        });

        DB::statement("ALTER TABLE ticket_notes ADD CONSTRAINT ticket_notes_visibility CHECK (visibility IN ('customer', 'internal'))");

        // Every move of a ticket's state and every change of its owner, who did it and why. Append-only.
        Schema::create('ticket_history', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->foreignId('ticket_id')->constrained('tickets')->restrictOnDelete();
            $table->string('event', 12);                                    // state | owner
            $table->string('from_value', 40)->nullable();
            $table->string('to_value', 40)->nullable();
            $table->string('note', 300)->nullable();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('created_at');

            $table->index(['ticket_id', 'created_at']);
        });

        // Two more things can be timed: the first reply to a ticket, and its resolution.
        DB::statement('ALTER TABLE sla_policies DROP CONSTRAINT sla_policies_kind_valid');
        DB::statement("ALTER TABLE sla_policies ADD CONSTRAINT sla_policies_kind_valid CHECK (kind IN ('first_response','followup','task','quotation_response','approval','ticket_response','ticket_resolution'))");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE sla_policies DROP CONSTRAINT sla_policies_kind_valid');
        DB::statement("ALTER TABLE sla_policies ADD CONSTRAINT sla_policies_kind_valid CHECK (kind IN ('first_response','followup','task','quotation_response','approval'))");
        Schema::dropIfExists('ticket_history');
        Schema::dropIfExists('ticket_notes');
        Schema::dropIfExists('tickets');
        Schema::dropIfExists('ticket_categories');
    }
};

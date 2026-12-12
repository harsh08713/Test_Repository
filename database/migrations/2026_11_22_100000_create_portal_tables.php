<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The customer portal (brief §6.8): a sign-in of its own for a customer's people, never a staff `users` row (no roles, no company membership, no
 * branches). An account belongs to one company and one approved customer ledger and sees only that customer's records. It is never deleted: access is
 * revoked (with a reason) and may be opened again by a new invitation. What a customer did through the portal is kept in `portal_events`, append-only.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('portal_users', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->foreignId('customer_ledger_id')->constrained('ledgers')->restrictOnDelete();
            $table->foreignId('location_id')->constrained('locations')->restrictOnDelete();   // the branch that serves them: tickets they raise go there
            $table->string('name', 150);
            $table->string('email', 150)->unique();                                             // one account per address, ever (see docs/customer-portal.md)
            $table->string('mobile', 20)->nullable();
            $table->string('password')->nullable();                                              // null until the invitation is accepted
            $table->string('state', 10)->default('invited');                                     // invited | active | revoked
            $table->char('token_hash', 64)->nullable()->unique();                               // sha256 of the one link that is out (invitation or reset)
            $table->string('token_purpose', 10)->nullable();                                     // invite | reset
            $table->dateTime('token_expires_at')->nullable();
            $table->dateTime('invited_at')->nullable();
            $table->foreignId('invited_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('activated_at')->nullable();
            $table->dateTime('last_login_at')->nullable();
            $table->dateTime('revoked_at')->nullable();
            $table->foreignId('revoked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('revoke_reason', 300)->nullable();
            $table->rememberToken();
            $table->timestamps();

            $table->index(['company_id', 'customer_ledger_id']);
            $table->index(['company_id', 'state']);
        });

        DB::statement("ALTER TABLE portal_users ADD CONSTRAINT portal_users_state_valid CHECK (state IN ('invited','active','revoked') AND (token_purpose IS NULL OR token_purpose IN ('invite','reset')))");

        // Everything that happened to or through an account: invited, signed in, a quotation answered, a ticket raised, a file downloaded, revoked…
        Schema::create('portal_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->foreignId('portal_user_id')->constrained('portal_users')->restrictOnDelete();
            $table->string('event', 30);
            $table->string('subject_type', 40)->nullable();
            $table->unsignedBigInteger('subject_id')->nullable();
            $table->string('detail', 300)->nullable();
            $table->foreignId('staff_id')->nullable()->constrained('users')->nullOnDelete();   // the staff member who did it (invite, revoke), if any
            $table->string('ip', 45)->nullable();
            $table->dateTime('created_at');

            $table->index(['portal_user_id', 'id']);
            $table->index(['company_id', 'event', 'created_at']);
        });

        // Who answered a quotation, wrote on a ticket or moved one, when it was the customer through the portal (the staff `actor_id` / `user_id` is then null).
        Schema::table('quotation_history', function (Blueprint $table) {
            $table->foreignId('portal_user_id')->nullable()->after('actor_id')->constrained('portal_users')->restrictOnDelete();
        });

        Schema::table('ticket_notes', function (Blueprint $table) {
            $table->foreignId('portal_user_id')->nullable()->after('user_id')->constrained('portal_users')->restrictOnDelete();
        });

        Schema::table('ticket_history', function (Blueprint $table) {
            $table->foreignId('portal_user_id')->nullable()->after('user_id')->constrained('portal_users')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        foreach (['ticket_history', 'ticket_notes', 'quotation_history'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->dropConstrainedForeignId('portal_user_id');
            });
        }

        Schema::dropIfExists('portal_events');
        Schema::dropIfExists('portal_users');
    }
};

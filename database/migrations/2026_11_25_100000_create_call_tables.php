<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Calls (CL1): the calls a person made and took — typed in on a screen or sent by a phone app over the API — with their talk time, the lead they were
 * with, a recording when there is one, and a quality review against the company's checklist; and the rules that hand new leads out (LA1).
 */
return new class extends Migration
{
    public function up(): void
    {
        // One call on one person's phone. What happened (direction, outcome, number, time, talk time) never changes; only a recording, the
        // "called back" stamp and the alert stamps are added later. A phone app sends its own id for each call so a call sent twice is kept once.
        Schema::create('phone_calls', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->string('direction', 8);                        // incoming | outgoing
            $table->string('outcome', 12);                         // connected | missed | rejected | not_answered | busy
            $table->string('channel', 10)->default('sim');         // sim | whatsapp | other
            $table->string('phone', 20);                           // a mobile as its ten digits; anything else as digits (and a leading +)
            $table->dateTime('started_at');
            $table->unsignedInteger('duration_seconds')->default(0);   // talk time; 0 unless connected
            $table->foreignId('lead_id')->nullable()->constrained('leads')->nullOnDelete();
            $table->string('source', 8)->default('manual');       // manual | device
            $table->string('device_call_id', 80)->nullable();
            $table->text('notes')->nullable();
            $table->string('recording_path')->nullable();
            $table->string('recording_name', 160)->nullable();
            $table->string('recording_mime', 60)->nullable();
            $table->unsignedInteger('recording_size')->nullable();
            $table->dateTime('recording_added_at')->nullable();
            $table->foreignId('recording_added_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('returned_at')->nullable();           // a missed call: when a later call with the number got through
            $table->unsignedBigInteger('returned_by_call_id')->nullable();
            $table->dateTime('alerted_at')->nullable();            // a missed call: the person was told (claimed once)
            $table->dateTime('escalated_at')->nullable();          // a missed call: the manager was told (claimed once)
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['company_id', 'user_id', 'started_at']);
            $table->index(['company_id', 'phone', 'started_at']);
            $table->index(['company_id', 'direction', 'outcome', 'started_at']);
            $table->unique(['company_id', 'user_id', 'device_call_id']);
        });

        // What a good call has: the company's own checklist (greeting, needs found, product explained, next step agreed…), each with a weight.
        Schema::create('call_checks', function (Blueprint $table) {
            $table->id();
            $table->masterColumns(withApproval: false);
            $table->string('name', 150);
            $table->unsignedTinyInteger('weight')->default(1);
            $table->unsignedSmallInteger('sort_order')->default(0);
        });

        // A review of one connected call by someone other than its caller. Immutable: the checklist is copied onto its lines, so changing the
        // checklist later never changes a review already made.
        Schema::create('call_reviews', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->foreignId('phone_call_id')->unique()->constrained('phone_calls')->restrictOnDelete();
            $table->foreignId('reviewer_id')->constrained('users')->restrictOnDelete();
            $table->decimal('score', 5, 2)->nullable();            // null when every check was "does not apply"
            $table->text('comments')->nullable();
            $table->dateTime('created_at');
        });

        Schema::create('call_review_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->foreignId('call_review_id')->constrained('call_reviews')->cascadeOnDelete();
            $table->foreignId('call_check_id')->nullable()->constrained('call_checks')->nullOnDelete();
            $table->string('check_name', 150);
            $table->unsignedTinyInteger('weight');
            $table->string('rating', 8);                           // yes | partly | no | na
            $table->unsignedSmallInteger('line_no');
        });

        // A rule that hands new leads in the pool to a list of people, in turn or to whoever has the fewest open leads. It acts as the person who
        // saved it (run_as), with that person's reach, through LeadTransferService — the same door as a hand-over on the screen.
        Schema::create('lead_assignment_rules', function (Blueprint $table) {
            $table->id();
            $table->masterColumns(withCode: false, withApproval: false);
            $table->locationColumn();
            $table->string('name', 150);
            $table->json('source_ids')->nullable();                // empty = any source
            $table->json('member_ids');                            // the people, in the order turns are taken
            $table->string('method', 16)->default('round_robin');  // round_robin | fewest_open
            $table->boolean('skip_on_leave')->default(true);
            $table->unsignedSmallInteger('priority')->default(100);
            $table->foreignId('run_as')->constrained('users')->restrictOnDelete();
            $table->dateTime('starts_at');                         // only leads that arrive from this moment
            $table->foreignId('last_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('last_assigned_at')->nullable();
            $table->unsignedInteger('assigned_count')->default(0);
            $table->string('last_problem', 500)->nullable();
            $table->dateTime('last_problem_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lead_assignment_rules');
        Schema::dropIfExists('call_review_lines');
        Schema::dropIfExists('call_reviews');
        Schema::dropIfExists('call_checks');
        Schema::dropIfExists('phone_calls');
    }
};

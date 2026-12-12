<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // An incentive scheme (brief §6.11): a plain master; what it pays is in its versions.
        Schema::create('commission_plans', function (Blueprint $table) {
            $table->id();
            $table->masterColumns(withApproval: false);
            $table->string('name');
        });

        // A version of a scheme: the rules it pays by and the dates it covers. A draft can be changed; a published one never is (a change is a new version), so every past run can
        // be traced to the rules it used.
        Schema::create('commission_plan_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->foreignId('commission_plan_id')->constrained('commission_plans')->restrictOnDelete();
            $table->unsignedSmallInteger('version');
            $table->date('effective_from');
            $table->date('effective_to')->nullable();
            $table->string('state', 10)->default('draft');                  // draft | published
            $table->string('returns', 8)->default('deduct');                // deduct | ignore — credit notes and returns in the period
            $table->string('notes', 500)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('published_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('published_at')->nullable();
            $table->timestamps();

            $table->unique(['commission_plan_id', 'version']);
        });

        DB::statement("ALTER TABLE commission_plan_versions ADD CONSTRAINT commission_versions_valid CHECK (state IN ('draft', 'published') AND `returns` IN ('deduct', 'ignore'))");

        // One rate of a version: for a salesperson, a team and/or a product group (blank = any). The most specific rule that matches a line pays it.
        Schema::create('commission_rules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->foreignId('commission_plan_version_id')->constrained('commission_plan_versions')->restrictOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('sales_team_id')->nullable()->constrained('sales_teams')->restrictOnDelete();
            $table->foreignId('item_group_id')->nullable()->constrained('item_groups')->restrictOnDelete();
            $table->decimal('rate_percent', 7, 4);
            $table->timestamps();

            $table->index('commission_plan_version_id');
        });

        DB::statement('ALTER TABLE commission_rules ADD CONSTRAINT commission_rules_rate CHECK (rate_percent >= 0 AND rate_percent <= 100)');

        // A calculation of a scheme for a period: an approval document. Its lines are worked out once, when it is calculated, and never change; a recalculation is a new run (the draft
        // it replaces is marked superseded; an approved one stays, and the new run pays only the difference).
        Schema::create('commission_runs', function (Blueprint $table) {
            $table->id();
            $table->masterColumns(withCode: false, withStatus: false);
            $table->string('run_number', 60);
            $table->foreignId('commission_plan_id')->constrained('commission_plans')->restrictOnDelete();
            $table->foreignId('commission_plan_version_id')->constrained('commission_plan_versions')->restrictOnDelete();
            $table->date('period_from');
            $table->date('period_to');
            $table->unsignedSmallInteger('run_version');
            $table->string('state', 12)->default('current');                // current | superseded
            $table->amount('base_amount');                                  // Σ the taxable value of the lines (returns negative)
            $table->amount('commission_amount');                            // Σ the commission of the lines
            $table->amount('already_approved');                             // Σ what approved runs of the same scheme and period paid before this one
            $table->amount('payable_amount');                               // commission − already approved: what this run adds (or takes back)
            $table->dateTime('calculated_at');
            $table->foreignId('calculated_by')->nullable()->constrained('users')->nullOnDelete();

            $table->unique(['company_id', 'run_number']);
            $table->unique(['commission_plan_id', 'period_from', 'period_to', 'run_version'], 'commission_runs_one_version');
        });

        DB::statement("ALTER TABLE commission_runs ADD CONSTRAINT commission_runs_valid CHECK (state IN ('current', 'superseded') AND period_to >= period_from)");

        // What a run is made of: one row per invoice line (and per returned line, negative) credited to a salesperson, with the rule and rate that paid it. Append-only.
        Schema::create('commission_run_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->foreignId('commission_run_id')->constrained('commission_runs')->restrictOnDelete();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->string('source', 8);                                    // invoice | return
            $table->unsignedBigInteger('source_line_id');
            $table->string('document_number', 40);
            $table->date('document_date');
            $table->string('item_name', 200);
            $table->foreignId('item_group_id')->nullable()->constrained('item_groups')->nullOnDelete();
            $table->amount('base');                                         // taxable value, net of discount, without tax (negative for a return)
            $table->decimal('rate_percent', 7, 4);
            $table->foreignId('commission_rule_id')->nullable()->constrained('commission_rules')->nullOnDelete();
            $table->amount('commission');

            $table->index(['commission_run_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('commission_run_lines');
        Schema::dropIfExists('commission_runs');
        Schema::dropIfExists('commission_rules');
        Schema::dropIfExists('commission_plan_versions');
        Schema::dropIfExists('commission_plans');
    }
};

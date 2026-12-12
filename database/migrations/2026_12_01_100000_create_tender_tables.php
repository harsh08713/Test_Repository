<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tenders (HC1): bids to government and private hospitals — GeM, the Central Public Procurement Portal, a state e-procurement site, a hospital's own
 * tender or an e-mailed enquiry. A **tender** is found (identified), studied, priced and then **approved** before the bid goes in (an approval document,
 * graded by the bid's value); it then moves through technical and financial evaluation to won (with the supply order, delivery date and performance
 * security) or lost / disqualified / no bid / cancelled. Money tied up in it — the **EMD** and the tender fee — is tracked until it is refunded or forfeited.
 *
 * Its **lines** are the items bid, the offered make / model, our rate before GST and, once the price bids are opened, the lowest (L1) rate. The **checklist**
 * is the papers the bid needs (copied from a standard list, ticked off before submission). **Bidders** are the other firms and what they quoted. The
 * **stage history** is append-only.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tenders', function (Blueprint $table) {
            $table->id();
            $table->masterColumns(withCode: false, withStatus: false);    // approval columns; a tender has no active/inactive status, its stage says where it stands
            $table->locationColumn();                                      // the branch that bids
            $table->string('tender_number', 40);                          // ours: TN/AHD/26-27/00001
            $table->string('reference_no', 100)->nullable();              // the buyer's: GeM bid number, tender ID on the portal
            $table->string('portal', 12);                                  // gem | cppp | state | hospital | email | other
            $table->string('buyer_type', 24);                              // government_hospital | medical_college | central_psu | defence | municipal | private_hospital | trust_hospital | other
            $table->foreignId('buyer_ledger_id')->nullable()->constrained('ledgers')->restrictOnDelete();   // an approved customer, when the buyer is one
            $table->string('buyer_name', 200);                             // the tendering authority, as on the notice
            $table->string('department', 150)->nullable();
            $table->string('buyer_city', 100)->nullable();
            $table->char('place_of_supply', 2);                            // GST state code of the buyer: CGST + SGST within the branch's state, IGST otherwise
            $table->string('title', 300);
            $table->text('scope')->nullable();
            $table->foreignId('owner_id')->nullable()->constrained('users')->nullOnDelete();   // who handles the bid
            $table->date('published_on')->nullable();
            $table->dateTime('prebid_at')->nullable();
            $table->dateTime('due_at');                                   // bid submission closes
            $table->dateTime('opens_at')->nullable();                     // technical bid opening
            $table->decimal('estimated_value', 15, 2)->nullable();        // the buyer's estimate, when published
            // money tied up in the bid
            $table->amount('emd_amount');                                  // earnest money deposit asked for (0 = none)
            $table->string('emd_mode', 10)->nullable();                    // dd | bg | online | exempt
            $table->string('emd_state', 10)->default('none');             // none | to_pay | paid | exempt | refunded | forfeited
            $table->date('emd_paid_on')->nullable();
            $table->string('emd_reference', 100)->nullable();             // DD / BG / UTR number
            $table->date('emd_valid_until')->nullable();                  // a bank guarantee's validity
            $table->date('emd_closed_on')->nullable();                    // refunded or forfeited on
            $table->string('emd_note', 300)->nullable();
            $table->amount('tender_fee');
            $table->date('tender_fee_paid_on')->nullable();
            // our bid (worked out by TenderService from the lines)
            $table->string('supply_type', 5)->default('intra');           // intra | inter
            $table->amount('taxable_value');
            $table->amount('tax_amount');
            $table->amount('bid_total');                                  // nearest rupee: what approval levels by amount read
            // where it stands (written only by TenderService)
            $table->string('stage', 14)->default('identified');
            $table->dateTime('stage_at');
            $table->dateTime('submitted_at')->nullable();
            $table->unsignedSmallInteger('our_rank')->nullable();         // 1 = L1
            $table->string('l1_bidder', 200)->nullable();
            $table->decimal('l1_value', 15, 2)->nullable();
            $table->string('award_reference', 100)->nullable();           // supply order / purchase order number
            $table->date('award_date')->nullable();
            $table->decimal('award_value', 15, 2)->nullable();
            $table->date('deliver_by')->nullable();
            $table->decimal('pbg_amount', 15, 2)->nullable();             // performance bank guarantee
            $table->date('pbg_valid_until')->nullable();
            $table->string('close_reason', 500)->nullable();              // no bid / lost / disqualified / cancelled: why

            $table->unique(['company_id', 'tender_number']);
            $table->index(['company_id', 'location_id', 'stage']);
            $table->index(['company_id', 'due_at']);
            $table->index(['company_id', 'emd_state']);
        });

        Schema::create('tender_items', function (Blueprint $table) {
            $table->id();
            $table->masterColumns(withCode: false, withApproval: false, withStatus: false);
            $table->foreignId('tender_id')->constrained('tenders')->restrictOnDelete();
            $table->unsignedSmallInteger('line_no');
            $table->foreignId('item_id')->constrained('items')->restrictOnDelete();
            $table->foreignId('unit_id')->constrained('units')->restrictOnDelete();
            $table->string('item_name', 200);
            $table->string('make_model', 150)->nullable();                // what we offer: make and model
            $table->string('specification', 500)->nullable();             // compliance with the asked specification
            $table->quantity('quantity');
            $table->decimal('rate', 15, 4);                               // ours, per line unit, before GST
            $table->decimal('gst_rate', 5, 2);                            // copied from the item when saved
            $table->amount('taxable');
            $table->amount('tax');
            $table->amount('total');
            $table->decimal('l1_rate', 15, 4)->nullable();                // the lowest rate quoted, once the price bids are opened

            $table->unique(['tender_id', 'line_no'], 'tender_items_line_unique');
            $table->index(['company_id', 'item_id']);
        });

        Schema::create('tender_checklist', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->foreignId('tender_id')->constrained('tenders')->restrictOnDelete();
            $table->unsignedSmallInteger('position');
            $table->string('name', 150);
            $table->boolean('required')->default(true);
            $table->dateTime('done_at')->nullable();
            $table->foreignId('done_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('note', 300)->nullable();
            $table->timestamps();

            $table->unique(['tender_id', 'name'], 'tender_checklist_name_unique');
        });

        Schema::create('tender_bidders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->foreignId('tender_id')->constrained('tenders')->restrictOnDelete();
            $table->string('name', 200);
            $table->decimal('quoted_value', 15, 2)->nullable();
            $table->unsignedSmallInteger('rank')->nullable();
            $table->boolean('qualified')->default(true);
            $table->string('note', 300)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['tender_id', 'name'], 'tender_bidders_name_unique');
        });

        Schema::create('tender_stage_history', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->foreignId('tender_id')->constrained('tenders')->restrictOnDelete();
            $table->string('from_stage', 14)->nullable();
            $table->string('to_stage', 14);
            $table->string('note', 500)->nullable();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('created_at');

            $table->index(['tender_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tender_stage_history');
        Schema::dropIfExists('tender_bidders');
        Schema::dropIfExists('tender_checklist');
        Schema::dropIfExists('tender_items');
        Schema::dropIfExists('tenders');
    }
};

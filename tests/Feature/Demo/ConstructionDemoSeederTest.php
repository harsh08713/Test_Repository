<?php

use App\Models\User;
use App\Modules\Accounting\Models\Voucher;
use App\Modules\Shared\Models\Company;
use App\Modules\Shared\Models\Scopes\Tenancy;
use Database\Seeders\ConstructionDemoSeeder;
use Database\Seeders\IndustryTemplateSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/*
 * The construction-contractor demo company (shown to a client): it is built from nothing through the real services and approvals, so a change to any of
 * them that breaks the story fails here. Checked: what each of the four client logins (Procurement, Billing, Planning, MD) finds waiting, that the books
 * balance and the stock never went negative, and that every main screen opens for them on this data. One seeding (~70 s), so one test.
 */

it('builds the construction demo company and every main screen opens for its four users', function () {
    Notification::fake();
    $this->seed(IndustryTemplateSeeder::class);
    $this->seed(ConstructionDemoSeeder::class);

    $company = Company::withoutGlobalScopes()->where('code', ConstructionDemoSeeder::CODE)->firstOrFail();
    $count = fn (string $table, array $where = []) => DB::table($table)->where('company_id', $company->id)->where($where)->count();
    $user = fn (string $who) => User::query()->where('email', "con.{$who}@zenvanta.test")->firstOrFail();

    // the projects (branches) and what was made
    expect($count('locations'))->toBe(6)
        ->and(DB::table('locations')->where('company_id', $company->id)->where('code', 'NSK')->value('gstin'))->toStartWith('27')
        ->and($count('items', ['approval_status' => 'approved']))->toBe(count(ConstructionDemoSeeder::materials()) + count(ConstructionDemoSeeder::boqItems()))
        ->and($count('tenders', ['stage' => 'won']))->toBe(5)
        ->and($count('tenders'))->toBe(10)
        ->and($count('purchase_orders'))->toBe(23)
        ->and($count('grns', ['approval_status' => 'approved']))->toBe(21)
        ->and($count('production_orders', ['state' => 'in_progress']))->toBe(9)
        ->and($count('loss_incidents'))->toBe(4);

    // something waits for each of the four: the MD (a ₹5 lakh+ order at level 2, an indent, vouchers), Billing (an order at level 1, a goods receipt), a draft each
    expect(DB::table('purchase_orders')->where('company_id', $company->id)->where('approval_status', 'pending')->count())->toBe(2)
        ->and($count('purchase_requisitions', ['approval_status' => 'pending']))->toBe(1)
        ->and($count('grns', ['approval_status' => 'pending']))->toBe(1)
        ->and($count('vouchers', ['approval_status' => 'pending']))->toBe(4)
        ->and($count('purchase_orders', ['approval_status' => 'draft']))->toBe(1);

    // the books balance, every posted voucher is in them, and project costs carry the project's cost centre
    $posted = Voucher::withoutGlobalScopes(Tenancy::SCOPES)->where('company_id', $company->id)->where('approval_status', 'approved')->pluck('id');
    $totals = DB::table('ledger_entries')->where('company_id', $company->id)->selectRaw('SUM(debit) dr, SUM(credit) cr, COUNT(DISTINCT voucher_id) n')->first();
    expect((string) $totals->dr)->toBe((string) $totals->cr)
        ->and((int) $totals->n)->toBe($posted->count())
        ->and(DB::table('ledger_entries')->where('company_id', $company->id)->whereNotNull('cost_center_id')->count())->toBeGreaterThan(30);

    // stock: never negative; expired cement is still at Vadodara (expiry watch), material was issued against the work packages
    expect((float) DB::table('stock_balances')->where('company_id', $company->id)->min('quantity'))->toBeGreaterThanOrEqual(0.0)
        ->and(DB::table('batches')->join('stock_balances', 'stock_balances.batch_key', '=', 'batches.id')->where('stock_balances.company_id', $company->id)
            ->where('stock_balances.quantity', '>', 0)->where('batches.expiry_date', '<', now()->toDateString())->exists())->toBeTrue()
        ->and(DB::table('production_issues')->where('company_id', $company->id)->count())->toBeGreaterThan(30);

    // seeding again changes nothing
    $this->seed(ConstructionDemoSeeder::class);
    expect($count('purchase_orders'))->toBe(23);

    // every main screen opens for the users who will present it
    $tender = DB::table('tenders')->where('company_id', $company->id)->where('stage', 'won')->value('id');
    $openRfq = DB::table('rfqs')->where('company_id', $company->id)->where('state', 'sent')->value('id');
    $lateOrder = DB::table('purchase_orders')->where('company_id', $company->id)->where('approval_status', 'approved')->where('state', 'open')->orderBy('expected_date')->value('id');
    $pendingReceipt = DB::table('grns')->where('company_id', $company->id)->where('approval_status', 'pending')->value('id');
    $voucher = DB::table('vouchers')->where('company_id', $company->id)->where('voucher_type', 'journal')->where('approval_status', 'approved')->value('id');
    $package = DB::table('production_orders')->where('company_id', $company->id)->where('state', 'in_progress')->value('id');
    $incident = DB::table('loss_incidents')->where('company_id', $company->id)->value('id');
    $jobWork = DB::table('job_work_orders')->where('company_id', $company->id)->value('id');

    $screens = [
        'md' => ['/', '/executive', '/approvals', '/procurement/orders', '/procurement/requisitions', '/tenders', "/tenders/{$tender}", '/accounts/vouchers', '/reports/trial-balance',
            '/finance/budgets', '/finance/variance', '/losses', "/losses/{$incident}", '/inventory/stock', '/inventory/batches', '/production/orders', '/maintenance/orders', '/quality/inspections'],
        'procurement' => ['/', '/procurement/dashboard', '/procurement/requisitions', '/procurement/rfqs', "/procurement/rfqs/{$openRfq}", '/procurement/orders', "/procurement/orders/{$lateOrder}",
            '/procurement/receipts', '/procurement/returns', '/procurement/reorder', '/procurement/vendor-performance', '/job-work', "/job-work/{$jobWork}"],
        'billing' => ['/', '/accounts/vouchers', "/accounts/vouchers/{$voucher}", '/accounts/controls', '/reports/trial-balance', '/reports/day-book', '/procurement/receipts',
            "/procurement/receipts/{$pendingReceipt}", '/finance/cost-centres', '/finance/budgets', '/tenders'],
        'planning' => ['/', '/production/planning', '/production/orders', "/production/orders/{$package}", '/production/boms', '/production/dashboard', '/inventory/stock', '/inventory/dashboard',
            '/tenders', "/tenders/{$tender}", '/crm/leads', '/tasks', '/procurement/requisitions'],
    ];

    foreach ($screens as $who => $paths) {
        $person = $user($who);

        foreach ($paths as $path) {
            $response = $this->actingAs($person)->followingRedirects()->get($path);   // "/" sends a person to their home page
            expect($response->status())->toBe(200, "{$who} {$path} answered {$response->status()}");
        }
    }
})->group('demo');

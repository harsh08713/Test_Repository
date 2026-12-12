<?php

namespace Database\Seeders;

use App\Models\User;
use App\Modules\Accounting\Models\Voucher;
use App\Modules\Accounting\Services\FinancialYears;
use App\Modules\Accounting\Services\VoucherService;
use App\Modules\CRM\Enums\LeadStage;
use App\Modules\CRM\Models\FollowupOutcome;
use App\Modules\CRM\Models\LeadSource;
use App\Modules\CRM\Models\LostReason;
use App\Modules\CRM\Services\FollowupService;
use App\Modules\CRM\Services\LeadService;
use App\Modules\Finance\Models\CostCenter;
use App\Modules\Finance\Services\BudgetService;
use App\Modules\Industry\Models\IndustryTemplate;
use App\Modules\Industry\Models\LossCategory;
use App\Modules\Industry\Services\IndustryTemplateService;
use App\Modules\Inventory\Models\Batch;
use App\Modules\Inventory\Models\StockMovement;
use App\Modules\Inventory\Services\StockService;
use App\Modules\JobWork\Models\JobWorkOrder;
use App\Modules\JobWork\Services\JobWorkService;
use App\Modules\Loss\Services\LossCalculationService;
use App\Modules\Loss\Services\LossIncidentService;
use App\Modules\Loss\Services\LossSources;
use App\Modules\Loss\Services\LossWorkflowService;
use App\Modules\Maintenance\Models\Asset;
use App\Modules\Maintenance\Models\MaintenanceOrder;
use App\Modules\Maintenance\Services\AssetService;
use App\Modules\Maintenance\Services\MaintenanceOrderService;
use App\Modules\Maintenance\Services\MaintenancePlanService;
use App\Modules\Masters\Actions\SeedCompanyDefaults;
use App\Modules\Masters\Enums\LedgerType;
use App\Modules\Masters\Models\AccountGroup;
use App\Modules\Masters\Models\Department;
use App\Modules\Masters\Models\Designation;
use App\Modules\Masters\Models\Item;
use App\Modules\Masters\Models\ItemGroup;
use App\Modules\Masters\Models\Ledger;
use App\Modules\Masters\Models\State;
use App\Modules\Masters\Models\Unit;
use App\Modules\Masters\Services\ItemService;
use App\Modules\Masters\Services\ItemWorkflow;
use App\Modules\Masters\Services\LedgerService;
use App\Modules\Procurement\Models\Grn;
use App\Modules\Procurement\Models\PurchaseOrder;
use App\Modules\Procurement\Models\PurchaseRequisition;
use App\Modules\Procurement\Models\Rfq;
use App\Modules\Procurement\Services\GrnService;
use App\Modules\Procurement\Services\PurchaseOrderService;
use App\Modules\Procurement\Services\PurchaseRequisitionService;
use App\Modules\Procurement\Services\PurchaseReturnService;
use App\Modules\Procurement\Services\RfqService;
use App\Modules\Production\Models\Bom;
use App\Modules\Production\Models\ProductionOrder;
use App\Modules\Production\Services\BomService;
use App\Modules\Production\Services\ProductionOrderService;
use App\Modules\Quality\Models\NonConformance;
use App\Modules\Quality\Services\InspectionPlanService;
use App\Modules\Quality\Services\InspectionService;
use App\Modules\Quality\Services\NonConformanceService;
use App\Modules\Shared\Models\ApprovalLevel;
use App\Modules\Shared\Models\Company;
use App\Modules\Shared\Models\Location;
use App\Modules\Shared\Rules\Gstin;
use App\Modules\Shared\Services\ApprovalService;
use App\Modules\Shared\Services\SettingsService;
use App\Modules\Shared\Tenancy\TenantContext;
use App\Modules\Tenders\Enums\TenderStage;
use App\Modules\Tenders\Models\Tender;
use App\Modules\Tenders\Services\TenderService;
use App\Modules\Workspace\Services\TaskService;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * A demo company for a **construction contractor**: **Vastukar Infraprojects Pvt Ltd**, Ahmedabad, running five projects (each a branch of its own, because
 * the system has no project master: a branch keeps its own stock, number series and GST registration) and a head office with the central store. Built for a
 * client presentation, entirely through the real services and approvals, at the moments things "happened" (Carbon::withTestNow), so every screen has history:
 *
 *  - 6 branches: Ahmedabad head office & central store, and sites at Shela (residential towers, private developer), Vadodara (district hospital block,
 *    PWD), Sanand (pharma warehouse, private), Rajkot (elevated reservoir and DI rising main, water supply division) and Nashik (commercial complex, its own
 *    Maharashtra GSTIN);
 *  - 4 logins for the four users the client named — Procurement, Billing, Planning, MD — plus a site store keeper, a QA/QC engineer, a plant & machinery
 *    in-charge and an ERP administrator, so that maker and checker are always different people;
 *  - 18 suppliers and sub-contractors (GSTIN, PAN, bank), 5 clients, 2 banks, 3 cash books and the accounts the entries need;
 *  - 40 construction materials (cement batch-tracked with a 90-day shelf life, TMT bars bought by the tonne and stocked by the kilogram) and 13 BOQ work items;
 *  - each client's contract as a **won tender** with its BOQ lines, work order number, contract value, completion date and performance guarantee, and five
 *    tenders in the pipeline (identified, preparing, submitted, technical evaluation, lost);
 *  - indents → supplier quotations → purchase orders (approved by Billing, and by the MD from ₹5 lakh) → goods receipts with rejections → debit notes,
 *    transfers from the central store to the sites, a job-work order to the bar-bending yard, expired cement;
 *  - "work packages": a bill of materials per BOQ item holds the material constants (cement bags per m³ of RCC…), and a production order per package carries
 *    the planned quantity, so material issued is compared with what the BOQ quantity needs (the material plan reads them too);
 *  - plant & machinery with preventive schedules and breakdowns, incoming steel and concrete cube inspections, losses under the Construction template charged
 *    to project cost centres with budgets, and the books: RA bills, client receipts with TDS / retention, supplier and sub-contractor bills and payments,
 *    site petty cash — every line of a project carrying the project's cost centre;
 *  - six new-project enquiries and a few tasks.
 *
 * Every firm, person, number, GSTIN, PAN, bank account, tender and work order reference is fictitious; GSTINs carry valid check characters so they pass
 * validation. GST rates are examples — check each HSN / SAC against the current notification before use. Never run this in production.
 */
class ConstructionDemoSeeder extends Seeder
{
    public const CODE = 'VKI';

    /** [code, name, city, state, GST state code, PIN, latitude, longitude] */
    private const SITES = [
        ['AHD', 'Head Office & Central Store, Ahmedabad', 'Ahmedabad', 'Gujarat', '24', '380054', 23.0395, 72.5160],
        ['SHL', 'Site – Aakruti Heights, Shela', 'Ahmedabad', 'Gujarat', '24', '380058', 22.9946, 72.4628],
        ['VDR', 'Site – District Hospital Block, Vadodara', 'Vadodara', 'Gujarat', '24', '390001', 22.3072, 73.1812],
        ['SND', 'Site – Pharma Warehouse, Sanand GIDC', 'Sanand', 'Gujarat', '24', '382110', 22.9926, 72.3818],
        ['RJT', 'Site – Water Supply ESR & Rising Main, Rajkot', 'Rajkot', 'Gujarat', '24', '360005', 22.3039, 70.8022],
        ['NSK', 'Site – Commercial Complex, Nashik', 'Nashik', 'Maharashtra', '27', '422005', 19.9975, 73.7898],
    ];

    private const PO_TERMS = "Delivery to the site stores; unloading by the supplier.\nTest certificate / mill TC with every lot.\nPayment 45 days from receipt of material and invoice.\nRates are before GST; GST extra as applicable.";

    /** Papers of the standard (medical-equipment) tender checklist that do not apply to a works contract: kept, but not required. */
    private const NOT_FOR_WORKS = [
        'Technical compliance statement (point by point)', 'Manufacturer’s authorisation (MAF)', 'Product brochure and data sheets',
        'Quality certificates (ISO 13485 / CE / US FDA / BIS)', 'CDSCO import / manufacturing licence', 'Past supply orders (performance proof)',
    ];

    private const COMPETITORS = ['Sthapatya Constructions', 'Navnirman Infra LLP', 'Prabhat Builders & Contractors', 'Shubham Civil Engineers', 'Om Infrastructure Projects', 'Kalpavruksh Buildcon'];

    private CarbonImmutable $today;

    /** The real moment the seeder runs: nothing is dated later than this (a demo seeded at night must not hold "today 16:00" entries). */
    private CarbonImmutable $now;

    /** @var array<string, Location> */
    private array $sites = [];

    /** @var array<string, User> */
    private array $people = [];

    /** @var array<string, Ledger> */
    private array $ledgers = [];

    /** @var array<string, CostCenter> */
    private array $centres = [];

    /** @var array<string, Bom> */
    private array $boms = [];

    /** @var array<string, PurchaseRequisition> */
    private array $requisitions = [];

    /** @var array<string, PurchaseOrder> */
    private array $orders = [];

    /** @var array<string, Grn> key "<order>#<days ago>" */
    private array $receipts = [];

    /** @var array<string, ProductionOrder> */
    private array $packages = [];

    /** @var array<string, string> work package => branch code */
    private array $packageSite = [];

    private ?JobWorkOrder $jobWork = null;

    private ?MaintenanceOrder $breakdown = null;

    /** @var list<array{0: CarbonImmutable, 1: int, 2: \Closure(): mixed}> */
    private array $timeline = [];

    public function run(): void
    {
        $this->now = CarbonImmutable::now();
        $this->today = $this->now->startOfDay();

        // nobody may be "signed in" while another company is built: an earlier seeder's acting user is not a member of it, and the tenant checks run as them
        Auth::forgetGuards();
        app(TenantContext::class)->flush();

        $pan = 'AADCV5521K';
        $company = Company::withoutGlobalScopes()->firstOrCreate(['code' => self::CODE], [
            'name' => 'Vastukar Infraprojects Pvt Ltd', 'legal_name' => 'Vastukar Infraprojects Pvt Ltd', 'status' => 'active', 'base_currency' => 'INR',
            'financial_year_start_month' => 4, 'gstin' => $this->gstin('24', $pan), 'pan' => $pan, 'state' => 'Gujarat', 'state_code' => '24',
            'city' => 'Ahmedabad', 'pin_code' => '380054', 'email' => 'accounts@vastukar.test', 'phone' => '079-48000000',
        ]);

        if (Item::withoutGlobalScopes()->where('company_id', $company->id)->exists()) {
            return;   // already seeded
        }

        foreach (self::SITES as [$code, $name, $city, $state, $stateCode, $pin, $lat, $lng]) {
            $this->sites[$code] = $this->location($company, $code, $name, $city, $state, $stateCode, $pin, $lat, $lng);
        }

        app(SeedCompanyDefaults::class)->run($company);
        $this->masters($company);
        $this->users($company);

        app(TenantContext::class)->withCompany($company->id, function () use ($company) {
            $this->approvalLevels($company);
            $this->suppliers();
            $this->clientsBanksAndAccounts();
            $this->items();
            $this->costCentres();
            $this->billsOfMaterials();
            $this->plantAndMachinery();

            // the dated story of the last four months: everything that moves stock is played back in time order
            $this->procurement();
            $this->workPackages();
            $this->jobWorkAndBreakdowns();
            $this->play();

            $this->quality();
            $this->tenders();
            $this->losses();
            $this->budgets();
            $this->books($company);
            $this->enquiries();
            $this->tasks();

            app(MaintenanceOrderService::class)->generateDue();   // preventive orders that fall due within their lead days
            app(SettingsService::class)->set('system.demo_data', true, $company->id);
            $construction = IndustryTemplate::query()->where('code', 'construction')->value('id');
            DB::table('items')->where('company_id', $company->id)->whereNull('industry_template_id')->update(['industry_template_id' => $construction]);
        });

        Auth::forgetGuards();
    }

    // ---- company set-up ------------------------------------------------------------------------------------------------

    private function masters(Company $company): void
    {
        $make = function (string $class, array $attributes) use ($company): Model {
            $existing = $class::withoutGlobalScopes()->where('company_id', $company->id)->where('code', $attributes['code'])->first();

            if ($existing !== null) {
                return $existing;
            }

            $model = new $class($attributes);
            $model->forceFill(['company_id' => $company->id])->save();

            return $model;
        };

        foreach ([['PRJ', 'Projects & Execution'], ['PLN', 'Planning & Estimation'], ['PUR', 'Procurement'], ['ACC', 'Billing & Accounts'], ['STR', 'Stores'],
            ['QAC', 'QA / QC'], ['PNM', 'Plant & Machinery'], ['MGT', 'Management']] as [$code, $name]) {
            $make(Department::class, ['code' => $code, 'name' => $name]);
        }

        foreach ([['MD', 'Managing Director'], ['PM', 'Project Manager'], ['SE', 'Site Engineer'], ['PE', 'Planning Engineer'], ['QS', 'Quantity Surveyor / Billing Engineer'],
            ['SK', 'Store Keeper'], ['PO', 'Purchase Officer'], ['QE', 'QA/QC Engineer']] as [$code, $name]) {
            $make(Designation::class, ['code' => $code, 'name' => $name]);
        }

        $materials = $make(ItemGroup::class, ['code' => 'CN-MAT', 'name' => 'Construction Materials']);

        foreach ([['CN-CEM', 'Cement & Concrete'], ['CN-STL', 'Steel & Reinforcement'], ['CN-AGG', 'Sand & Aggregates'], ['CN-MAS', 'Bricks & Blocks'], ['CN-PLB', 'Plumbing & Water Supply'],
            ['CN-ELE', 'Electrical'], ['CN-FIN', 'Finishing Materials'], ['CN-SHT', 'Shuttering & Formwork'], ['CN-SAF', 'Safety (PPE)'], ['CN-POL', 'Oils, Lubricants & Spares']] as [$code, $name]) {
            $make(ItemGroup::class, ['code' => $code, 'name' => $name, 'parent_id' => $materials->getKey()]);
        }

        $make(ItemGroup::class, ['code' => 'CN-BOQ', 'name' => 'BOQ Work Items (contract)']);
    }

    private function users(Company $company): void
    {
        // [key, name, e-mail, roles] — the four users the client named, then the people who make the other side of each maker–checker pair
        $people = [
            ['md', 'Mahendra Desai (MD)', 'con.md@zenvanta.test', ['Management', 'Finance Controller']],
            ['procurement', 'Prakash Joshi (Procurement)', 'con.procurement@zenvanta.test', ['Purchase User']],
            ['billing', 'Bhavna Trivedi (Billing & Accounts)', 'con.billing@zenvanta.test', ['Accounts User']],
            ['planning', 'Pankaj Rathod (Planning)', 'con.planning@zenvanta.test', ['Production Manager', 'Tender Executive']],
            ['store', 'Suresh Parmar (Site Stores)', 'con.store@zenvanta.test', ['Inventory User']],
            ['qa', 'Kiran Solanki (QA/QC)', 'con.qa@zenvanta.test', ['Quality/Loss Manager', 'Quality Inspector']],
            ['plant', 'Mohan Chauhan (Plant & Machinery)', 'con.plant@zenvanta.test', ['Maintenance Manager']],
            ['admin', 'Ashok Mehta (ERP Administrator)', 'con.admin@zenvanta.test', ['Company Admin']],
        ];

        foreach ($people as [$key, $name, $email, $roles]) {
            $user = User::query()->firstOrCreate(['email' => $email], ['name' => $name, 'password' => 'password', 'default_company_id' => $company->id, 'is_active' => true]);
            $user->syncRoles($roles);
            DB::table('company_user')->updateOrInsert(['company_id' => $company->id, 'user_id' => $user->id], ['all_locations' => true, 'created_at' => now(), 'updated_at' => now()]);
            $this->people[$key] = $user;
        }

        // the demo Super Admin (when the main demo is seeded) can switch to this company too
        $admin = User::query()->where('email', 'admin@zenvanta.test')->first();
        $admin === null || DB::table('company_user')->updateOrInsert(['company_id' => $company->id, 'user_id' => $admin->id], ['all_locations' => true, 'created_at' => now(), 'updated_at' => now()]);
    }

    /** Purchase orders: Billing checks every order; the MD signs off orders of ₹5 lakh and above. A bid (tender) is approved by the MD. */
    private function approvalLevels(Company $company): void
    {
        foreach ([[1, 'Billing check (rates against quotation and indent)', 'Accounts User', null], [2, 'MD (₹5 lakh and above)', 'Finance Controller', '500000']] as [$level, $name, $role, $from]) {
            ApprovalLevel::query()->create([
                'company_id' => $company->id, 'document_type' => 'purchase_order', 'level' => $level, 'name' => $name, 'approver_role' => $role, 'due_hours' => 24, 'amount_from' => $from,
            ]);
        }

        ApprovalLevel::query()->create([
            'company_id' => $company->id, 'document_type' => 'tender', 'level' => 1, 'name' => 'MD', 'approver_role' => 'Management', 'due_hours' => 24, 'amount_from' => null,
        ]);
    }

    // ---- ledgers ---------------------------------------------------------------------------------------------------------

    private function suppliers(): void
    {
        // [key, name, state code, city, PIN, PAN, contact, designation, mobile, e-mail, bank, branch, account number, IFSC, credit days, lead days]
        $suppliers = [
            ['cement', 'Shree Ambika Cement Agency', '24', 'Ahmedabad', '382445', 'ABRFS4410K', 'Rakesh Agrawal', 'Proprietor', '9825041101', 'orders@ambikacement.test', 'HDFC Bank', 'Vatva', '50200041101001', 'HDFC0004110', '45', '4'],
            ['cement2', 'Sardar Cement & Building Materials', '24', 'Ahmedabad', '382350', 'AAJFS7720L', 'Hitesh Patel', 'Partner', '9825041102', 'sales@sardarcement.test', 'Bank of Baroda', 'Naroda', '12340041102', 'BARB0NARODA', '30', '5'],
            ['steel', 'Gujarat Ispat TMT Traders Pvt Ltd', '24', 'Ahmedabad', '382405', 'AAGCG5530M', 'Mukesh Jain', 'Sales Manager', '9825041103', 'sales@gujaratispat.test', 'ICICI Bank', 'Narol', '004105041103', 'ICIC0000411', '45', '3'],
            ['steel2', 'Mahalaxmi Steel Corporation', '24', 'Ahmedabad', '382330', 'ACMFM6640N', 'Dinesh Shah', 'Partner', '9825041104', 'orders@mahalaxmisteel.test', 'Axis Bank', 'Odhav', '917020041104', 'UTIB0000411', '30', '4'],
            ['quarry', 'Narmada Sand & Aggregates', '24', 'Vadodara', '391740', 'ADNFN3350P', 'Bharat Rabari', 'Partner', '9825041105', 'dispatch@narmadaagg.test', 'State Bank of India', 'Savli', '30041105000', 'SBIN0004110', '30', '3'],
            ['rmc', 'Setu Readymix Concrete LLP', '24', 'Vadodara', '390016', 'AAVFS8860Q', 'Nikunj Bhatt', 'Plant Manager', '9825041106', 'plant@seturmc.test', 'HDFC Bank', 'Makarpura', '50200041106001', 'HDFC0004111', '30', '2'],
            ['rmc2', 'Unnati RMC Pvt Ltd', '24', 'Sanand', '382170', 'AABCU2270R', 'Sagar Thakkar', 'Sales Head', '9825041107', 'orders@unnatirmc.test', 'Kotak Mahindra Bank', 'Sanand', '4111041107', 'KKBK0004111', '30', '1'],
            ['bricks', 'Sahjanand Bricks & AAC Blocks', '24', 'Changodar', '382213', 'AEKFS1180S', 'Ghanshyam Prajapati', 'Proprietor', '9825041108', 'sales@sahjanandbricks.test', 'Bank of Baroda', 'Changodar', '12340041108', 'BARB0CHANGO', '30', '3'],
            ['pipes', 'Jalpath Pipes & Fittings Pvt Ltd', '24', 'Rajkot', '360024', 'AACCJ4490T', 'Vipul Kotecha', 'Key Account Manager', '9825041109', 'projects@jalpathpipes.test', 'ICICI Bank', 'Aji GIDC', '004105041109', 'ICIC0000412', '45', '7'],
            ['elec', 'Prakash Electricals & Lighting', '24', 'Ahmedabad', '380001', 'AFPFP5510U', 'Paresh Soni', 'Partner', '9825041110', 'projects@prakashelec.test', 'HDFC Bank', 'Relief Road', '50200041110001', 'HDFC0004112', '30', '5'],
            ['finish', 'Kesar Tiles & Paints', '24', 'Ahmedabad', '380015', 'AGKFK6620V', 'Jayesh Modi', 'Partner', '9825041111', 'sales@kesartiles.test', 'Axis Bank', 'Satellite', '917020041111', 'UTIB0000412', '30', '6'],
            ['hardware', 'Mahavir Hardware & Safety Stores', '24', 'Ahmedabad', '380002', 'AHMFM7730W', 'Ketan Mehta', 'Proprietor', '9825041112', 'orders@mahavirhardware.test', 'State Bank of India', 'Kalupur', '30041112000', 'SBIN0004111', '30', '3'],
            ['nashik', 'Deccan Building Materials Pvt Ltd', '27', 'Nashik', '422010', 'AADCD8840X', 'Sachin Kulkarni', 'Branch Manager', '9822041113', 'nashik@deccanbm.test', 'Bank of Maharashtra', 'Satpur', '60041113000', 'MAHB0004111', '30', '3'],
            ['barbend', 'Om Sai Bar Bending Works', '24', 'Ahmedabad', '382210', 'AJOFO9950Y', 'Ramesh Yadav', 'Proprietor', '9825041114', 'omsaibbw@mail.test', 'Bank of Baroda', 'Sarkhej', '12340041114', 'BARB0SARKHE', '15', '2'],
            ['sub1', 'Ramesh Patel Civil Labour Contractor', '24', 'Ahmedabad', '382210', 'BQZPP1122A', 'Ramesh Patel', 'Proprietor', '9825041115', 'rpcivil@mail.test', 'State Bank of India', 'Bopal', '30041115000', 'SBIN0004112', '15', ''],
            ['sub2', 'Shiv Shakti Plumbing & Electrical Contractors', '24', 'Ahmedabad', '380052', 'AKSFS2233B', 'Manoj Rana', 'Partner', '9825041116', 'shivshakti.pe@mail.test', 'HDFC Bank', 'Thaltej', '50200041116001', 'HDFC0004113', '15', ''],
            ['hire', 'Mahadev Earthmovers & Crane Services', '24', 'Rajkot', '360003', 'ALMFM3344C', 'Jagdish Bharwad', 'Proprietor', '9825041117', 'mahadevcranes@mail.test', 'Kotak Mahindra Bank', 'Gondal Road', '4111041117', 'KKBK0004112', '15', ''],
            ['fuel', 'Highway Fuel Station', '24', 'Sanand', '382110', 'AMHFH4455D', 'Iqbal Memon', 'Manager', '9825041118', 'highwayfuel@mail.test', 'Bank of Baroda', 'Sanand', '12340041118', 'BARB0SANAND', '7', ''],
        ];

        foreach ($suppliers as [$key, $name, $state, $city, $pin, $pan, $person, $role, $mobile, $email, $bank, $branch, $number, $ifsc, $credit, $lead]) {
            // Billing onboards suppliers and sub-contractors (only it may keep bank details); the administrator checks the GST certificate and the cancelled cheque
            $ledger = $this->ledger(LedgerType::Supplier, $this->people['billing'], [
                'group' => '2230', 'name' => $name, 'legal_name' => $name, 'gstin' => $this->gstin($state, $pan), 'pan' => $pan, 'email' => $email,
                'credit_days' => $credit, 'lead_time_days' => $lead, 'payment_preferences' => ['NEFT', 'RTGS'],
            ], [
                'addresses' => $this->address($state, 'Shop '.(10 + (int) substr($mobile, -2)).', Highway Commercial Hub', $city, $pin),
                'contacts' => [['id' => '', 'name' => $person, 'designation' => $role, 'phone' => '', 'mobile' => $mobile, 'email' => $email, 'is_primary' => true]],
                'bank' => ['bank_name' => $bank, 'branch' => $branch, 'account_holder' => $name, 'account_type' => 'current', 'account_number' => $number, 'ifsc' => $ifsc],
            ]);
            $this->approveLedger($ledger, $this->people['billing'], $this->people['admin']);
            $this->ledgers[$key] = $ledger->fresh();
        }
    }

    private function clientsBanksAndAccounts(): void
    {
        $billing = $this->people['billing'];
        $admin = $this->people['admin'];

        // [key, name, kind, state, city, PIN, PAN (b2b), contact, designation, mobile, e-mail, credit days]
        $clients = [
            ['aakruti', 'Aakruti Landmark LLP', 'b2b', '24', 'Ahmedabad', '380058', 'ABAFA1001E', 'Nirav Shah', 'Director – Projects', '9824051201', 'projects@aakrutilandmark.test', '30'],
            ['pwd', 'Executive Engineer, PWD (Buildings) Division, Vadodara', 'b2c', '24', 'Vadodara', '390001', '', 'R. K. Parmar', 'Executive Engineer', '9824051202', 'ee.buildings.vdr@pwd.test', '60'],
            ['medivista', 'Medivista Pharma Pvt Ltd', 'b2b', '24', 'Sanand', '382110', 'AABCM1002F', 'Anand Krishnan', 'Head – Engineering', '9824051203', 'engineering@medivista.test', '30'],
            ['water', 'Executive Engineer, Water Supply Division, Rajkot', 'b2c', '24', 'Rajkot', '360001', '', 'H. D. Jadeja', 'Executive Engineer', '9824051204', 'ee.wsd.rjt@watersupply.test', '60'],
            ['godavari', 'Godavari Realty Developers Pvt Ltd', 'b2b', '27', 'Nashik', '422005', 'AABCG1003G', 'Amol Deshmukh', 'Managing Director', '9822051205', 'projects@godavarirealty.test', '30'],
        ];

        foreach ($clients as [$key, $name, $kind, $state, $city, $pin, $pan, $person, $role, $mobile, $email, $credit]) {
            $ledger = $this->ledger(LedgerType::Customer, $billing, [
                'group' => '1160', 'name' => $name, 'legal_name' => $name, 'customer_kind' => $kind, 'gstin' => $pan === '' ? '' : $this->gstin($state, $pan), 'pan' => $pan,
                'email' => $email, 'credit_days' => $credit, 'payment_preferences' => ['NEFT', 'RTGS'],
            ], [
                'addresses' => $this->address($state, $kind === 'b2c' ? 'Sardar Bhavan, Civil Lines' : 'Corporate House, '.(20 + (int) substr($mobile, -2)).' Ring Road', $city, $pin),
                'contacts' => [['id' => '', 'name' => $person, 'designation' => $role, 'phone' => '', 'mobile' => $mobile, 'email' => $email, 'is_primary' => true]],
            ]);
            $this->approveLedger($ledger, $billing, $admin);
            $this->ledgers[$key] = $ledger->fresh();
        }

        foreach ([
            ['hdfc', 'HDFC Bank – Current A/c 7781', 'HDFC Bank', 'C G Road, Ahmedabad', '50200077810001', 'HDFC0000778'],
            ['bob', 'Bank of Baroda – Cash Credit A/c 3305', 'Bank of Baroda', 'Ashram Road, Ahmedabad', '33050400003305', 'BARB0ASHRAM'],
        ] as [$key, $name, $bank, $branch, $number, $ifsc]) {
            $ledger = $this->ledger(LedgerType::Bank, $billing, ['group' => '1110', 'name' => $name], ['bank' => [
                'bank_name' => $bank, 'branch' => $branch, 'account_holder' => 'Vastukar Infraprojects Pvt Ltd', 'account_type' => 'current', 'account_number' => $number, 'ifsc' => $ifsc,
            ]]);
            $this->approveLedger($ledger, $billing, $admin);
            $this->ledgers[$key] = $ledger->fresh();
        }

        // [key, type, group, name]
        foreach ([
            ['cash', LedgerType::Cash, '1120', 'Cash in Hand – Head Office'], ['petty_shl', LedgerType::Cash, '1120', 'Site Petty Cash – Shela'], ['petty_vdr', LedgerType::Cash, '1120', 'Site Petty Cash – Vadodara'],
            ['capital', LedgerType::General, '2100', 'Share Capital'], ['reserve', LedgerType::General, '2110', 'General Reserve'], ['loan', LedgerType::General, '2330', 'Unsecured Loans – Directors'],
            ['revenue', LedgerType::General, '3100', 'Works Contract Receipts'], ['out_cgst', LedgerType::General, '2210', 'Output CGST'], ['out_sgst', LedgerType::General, '2210', 'Output SGST'],
            ['in_cgst', LedgerType::General, '2210', 'Input CGST'], ['in_sgst', LedgerType::General, '2210', 'Input SGST'], ['tds_payable', LedgerType::General, '2210', 'TDS Payable – Contractors (194C)'],
            ['tds', LedgerType::General, '1140', 'TDS Receivable (194C)'], ['gst_tds', LedgerType::General, '1140', 'GST TDS Receivable'], ['retention', LedgerType::General, '1140', 'Retention Money Receivable'],
            ['emd', LedgerType::General, '1130', 'EMD & Security Deposits'], ['adv_medivista', LedgerType::General, '2200', 'Mobilisation Advance – Medivista Pharma'],
            ['adv_godavari', LedgerType::General, '2200', 'Mobilisation Advance – Godavari Realty'],
            ['purchase', LedgerType::Expense, '4300', 'Purchase – Construction Materials'], ['subcontract', LedgerType::Expense, '4100', 'Sub-contract Labour Charges'],
            ['wages', LedgerType::Expense, '4100', 'Site Labour Wages'], ['diesel', LedgerType::Expense, '4100', 'Diesel & Fuel – Sites'], ['hire_charges', LedgerType::Expense, '4100', 'Plant & Machinery Hire Charges'],
            ['testing', LedgerType::Expense, '4100', 'Testing & Laboratory Charges'], ['site_exp', LedgerType::Expense, '4100', 'Site Expenses – General'],
            ['salaries', LedgerType::Expense, '4200', 'Staff Salaries'], ['rent', LedgerType::Expense, '4200', 'Office Rent'],
        ] as [$key, $type, $group, $name]) {
            $ledger = $this->ledger($type, $billing, ['group' => $group, 'name' => $name]);
            $this->approveLedger($ledger, $billing, $admin);
            $this->ledgers[$key] = $ledger->fresh();
        }
    }

    // ---- items --------------------------------------------------------------------------------------------------------------

    /**
     * Construction materials: [code, name, group, base unit, HSN, GST %, standard cost per base unit, [[alternative unit, factor]], shelf life in days (0 = not
     * batch-tracked), PO tolerance %].
     *
     * @return list<array{0: string, 1: string, 2: string, 3: string, 4: string, 5: string, 6: string, 7: list<array{0: string, 1: string}>, 8: int, 9: string}>
     */
    public static function materials(): array
    {
        $ton = [['TON', '1000']];

        return [
            ['CEM-OPC53', 'OPC 53 Grade Cement (50 kg bag)', 'CN-CEM', 'BAG', '2523', '18', '330', [], 90, '0'],
            ['CEM-PPC', 'PPC Cement (50 kg bag)', 'CN-CEM', 'BAG', '2523', '18', '310', [], 90, '0'],
            ['CEM-RMC25', 'Ready Mix Concrete M25', 'CN-CEM', 'CUM', '3824', '18', '4950', [], 0, '2'],
            ['CEM-RMC30', 'Ready Mix Concrete M30', 'CN-CEM', 'CUM', '3824', '18', '5400', [], 0, '2'],
            ['CEM-ADMX', 'Concrete Admixture – PCE Superplasticiser', 'CN-CEM', 'LTR', '3824', '18', '92', [], 0, '0'],
            ['STL-TMT08', 'TMT Bar Fe500D 8 mm', 'CN-STL', 'KG', '7214', '18', '56.50', $ton, 0, '2'],
            ['STL-TMT10', 'TMT Bar Fe500D 10 mm', 'CN-STL', 'KG', '7214', '18', '56.20', $ton, 0, '2'],
            ['STL-TMT12', 'TMT Bar Fe500D 12 mm', 'CN-STL', 'KG', '7214', '18', '55.90', $ton, 0, '2'],
            ['STL-TMT16', 'TMT Bar Fe500D 16 mm', 'CN-STL', 'KG', '7214', '18', '55.60', $ton, 0, '2'],
            ['STL-TMT20', 'TMT Bar Fe500D 20 mm', 'CN-STL', 'KG', '7214', '18', '55.60', $ton, 0, '2'],
            ['STL-TMT25', 'TMT Bar Fe500D 25 mm', 'CN-STL', 'KG', '7214', '18', '55.80', $ton, 0, '2'],
            ['STL-BW18', 'Binding Wire 18 SWG', 'CN-STL', 'KG', '7217', '18', '74', [], 0, '0'],
            ['STL-CBR', 'Cut & Bent Reinforcement Fe500D (from the bar-bending yard)', 'CN-STL', 'KG', '7214', '18', '', [], 0, '0'],
            ['AGG-RSAND', 'River Sand (Zone II)', 'CN-AGG', 'CUM', '2505', '5', '1650', [], 0, '5'],
            ['AGG-MSAND', 'Manufactured Sand (M-Sand)', 'CN-AGG', 'CUM', '2517', '5', '1050', [], 0, '5'],
            ['AGG-20MM', 'Coarse Aggregate 20 mm', 'CN-AGG', 'CUM', '2517', '5', '980', [], 0, '5'],
            ['AGG-10MM', 'Coarse Aggregate 10 mm', 'CN-AGG', 'CUM', '2517', '5', '1050', [], 0, '5'],
            ['AGG-GSB', 'Granular Sub-Base (GSB) Material', 'CN-AGG', 'CUM', '2517', '5', '780', [], 0, '5'],
            ['MAS-BRICK', 'First Class Red Clay Bricks (230×110×75 mm)', 'CN-MAS', 'NOS', '6901', '5', '7.80', [], 0, '2'],
            ['MAS-AAC', 'AAC Block 600×200×200 mm', 'CN-MAS', 'NOS', '6810', '18', '58', [], 0, '2'],
            ['MAS-FLYASH', 'Fly Ash Bricks (230×110×75 mm)', 'CN-MAS', 'NOS', '6815', '5', '5.40', [], 0, '2'],
            ['MAS-JMORT', 'AAC Block Jointing Mortar (40 kg bag)', 'CN-MAS', 'BAG', '3824', '18', '280', [], 0, '0'],
            ['PLB-UPVC110', 'uPVC SWR Pipe 110 mm (6 m length)', 'CN-PLB', 'NOS', '3917', '18', '1120', [], 0, '0'],
            ['PLB-CPVC25', 'CPVC Pipe 25 mm SDR 11 (3 m length)', 'CN-PLB', 'NOS', '3917', '18', '380', [], 0, '0'],
            ['PLB-DI200', 'DI Pipe K7 200 mm (5.5 m length)', 'CN-PLB', 'NOS', '7303', '18', '13800', [], 0, '0'],
            ['ELE-WIRE25', 'FR PVC Copper Wire 2.5 sq mm (90 m coil)', 'CN-ELE', 'NOS', '8544', '18', '2050', [], 0, '0'],
            ['ELE-CND25', 'PVC Conduit 25 mm Medium Duty (3 m)', 'CN-ELE', 'NOS', '3917', '18', '74', [], 0, '0'],
            ['FIN-VT600', 'Vitrified Tiles 600×600 mm (Double Charge)', 'CN-FIN', 'SQM', '6907', '18', '480', [], 0, '2'],
            ['FIN-PUTTY', 'Wall Putty (40 kg bag)', 'CN-FIN', 'BAG', '3214', '18', '640', [], 0, '0'],
            ['FIN-EXTPNT', 'Exterior Emulsion Paint', 'CN-FIN', 'LTR', '3209', '18', '245', [], 0, '0'],
            ['FIN-WPC', 'Integral Waterproofing Compound', 'CN-FIN', 'LTR', '3824', '18', '115', [], 0, '0'],
            ['SHT-PLY12', 'Shuttering Plywood 12 mm (8×4 ft)', 'CN-SHT', 'NOS', '4412', '18', '1380', [], 0, '0'],
            ['SHT-PROP', 'Adjustable Steel Prop 3.2 m', 'CN-SHT', 'NOS', '7308', '18', '1580', [], 0, '0'],
            ['SHT-OIL', 'Shuttering Oil', 'CN-SHT', 'LTR', '2710', '18', '82', [], 0, '0'],
            ['SHT-CVRBLK', 'Concrete Cover Blocks 40 mm', 'CN-SHT', 'NOS', '6810', '18', '3.20', [], 0, '0'],
            ['SAF-HELMET', 'Safety Helmet (IS 2925)', 'CN-SAF', 'NOS', '6506', '18', '135', [], 0, '0'],
            ['SAF-SHOES', 'Safety Shoes, Steel Toe', 'CN-SAF', 'PAIR', '6403', '18', '650', [], 0, '0'],
            ['SAF-HARNESS', 'Full Body Harness, Double Lanyard', 'CN-SAF', 'NOS', '6307', '18', '1780', [], 0, '0'],
            ['POL-HYDOIL', 'Hydraulic Oil ISO VG 68', 'CN-POL', 'LTR', '2710', '18', '158', [], 0, '0'],
            ['POL-GREASE', 'EP-2 Grease', 'CN-POL', 'KG', '2710', '18', '198', [], 0, '0'],
        ];
    }

    /**
     * The contract's BOQ items (works contract services, SAC 9954): [code, description, unit].
     *
     * @return list<array{0: string, 1: string, 2: string}>
     */
    public static function boqItems(): array
    {
        return [
            ['BOQ-EXC', 'Earthwork in excavation in all kinds of soil, lead up to 50 m', 'CUM'],
            ['BOQ-PCC15', 'PCC M15 (1:2:4) in foundations and plinth', 'CUM'],
            ['BOQ-RCC25', 'RCC M25, site-batched, in footings, columns, beams and slabs (excluding steel)', 'CUM'],
            ['BOQ-RCC25R', 'RCC M25 with ready-mix concrete (excluding steel)', 'CUM'],
            ['BOQ-REINF', 'Reinforcement Fe500D – cutting, bending, binding and placing', 'TON'],
            ['BOQ-BRK230', 'Brick masonry 230 mm in CM 1:6', 'CUM'],
            ['BOQ-AAC200', 'AAC block masonry 200 mm with jointing mortar', 'CUM'],
            ['BOQ-PLST12', 'Internal cement plaster 12 mm in CM 1:4', 'SQM'],
            ['BOQ-VTFLR', 'Vitrified tile flooring 600×600 mm on CM bed', 'SQM'],
            ['BOQ-WPTER', 'Terrace waterproofing with brick-bat coba and IPS', 'SQM'],
            ['BOQ-EXTPNT', 'Exterior emulsion paint, two coats over primer', 'SQM'],
            ['BOQ-DI200', 'Providing, laying and jointing DI K7 pipe 200 mm', 'MTR'],
            ['BOQ-GSB', 'Granular sub-base in trench bedding and roads', 'CUM'],
        ];
    }

    private function items(): void
    {
        $items = app(ItemService::class);
        $workflow = app(ItemWorkflow::class);
        $procurement = $this->people['procurement'];
        $store = $this->people['store'];
        $billing = $this->people['billing'];

        // reorder levels per site, in base units: [code => [[branch, minimum, reorder level, maximum]]]
        $levels = [
            'CEM-OPC53' => [['SHL', '200', '600', '2500']], 'CEM-PPC' => [['AHD', '50', '200', '1000'], ['VDR', '60', '150', '600']],
            'STL-TMT08' => [['SHL', '500', '2000', '6000']], 'MAS-BRICK' => [['VDR', '5000', '15000', '60000']], 'AGG-MSAND' => [['SHL', '10', '25', '80']],
            'PLB-DI200' => [['RJT', '20', '40', '150']], 'SAF-HELMET' => [['AHD', '20', '50', '200']], 'SAF-SHOES' => [['AHD', '10', '25', '120']],
        ];

        $rows = [];
        foreach (self::materials() as [$code, $name, $group, $unit, $hsn, $gst, $cost, $alt, $shelfLife, $tolerance]) {
            $rows[] = [$code, $name, $group, $unit, $hsn, $gst, $cost, $alt, $shelfLife, $tolerance];
        }
        foreach (self::boqItems() as [$code, $name, $unit]) {
            $rows[] = [$code, $name, 'CN-BOQ', $unit, '9954', '18', '', [], 0, '0'];
        }

        foreach ($rows as [$code, $name, $group, $unit, $hsn, $gst, $cost, $alt, $shelfLife, $tolerance]) {
            $item = $items->savePurchaseStage(null, [
                'item' => [
                    'name' => $name, 'description' => '', 'item_group_id' => (string) ItemGroup::query()->where('code', $group)->value('id'),
                    'base_unit_id' => $this->unit($unit), 'po_tolerance_percent' => $tolerance, 'hsn_code' => $hsn, 'gst_rate' => $gst, 'brand_id' => '', 'standard_cost' => $cost,
                ],
                'uoms' => array_map(fn (array $u) => ['id' => '', 'unit_id' => $this->unit($u[0]), 'factor' => $u[1]], $alt),
            ], $procurement);
            $workflow->sendToInventory($item, $procurement);
            $items->saveInventoryStage($item->fresh(), [
                'inventory' => ['code' => $code, 'tracking' => $shelfLife > 0 ? 'batch' : 'none', 'has_expiry' => $shelfLife > 0, 'shelf_life_days' => $shelfLife > 0 ? (string) $shelfLife : ''],
                'aliases' => [],
                'locations' => array_map(fn (array $l) => ['id' => '', 'location_id' => (string) $this->sites[$l[0]]->id, 'minimum_stock' => $l[1], 'reorder_level' => $l[2], 'maximum_stock' => $l[3]], $levels[$code] ?? []),
            ], $store);
            $workflow->submit($item->fresh(), $store);
            $workflow->approve($item->fresh(), $billing, 'HSN, GST rate and unit checked against the supplier’s invoice');
        }
    }

    private function costCentres(): void
    {
        Auth::setUser($this->people['billing']);

        foreach ([
            ['HO-OVH', 'Head office overheads', 'AHD'], ['HO-STR', 'Central store', 'AHD'], ['PLANT', 'Plant & machinery pool', 'AHD'],
            ['PRJ-SHL', 'Aakruti Heights, Shela – residential towers', 'SHL'], ['PRJ-VDR', 'District hospital block, Vadodara', 'VDR'],
            ['PRJ-SND', 'Pharma warehouse & admin block, Sanand', 'SND'], ['PRJ-RJT', 'Water supply ESR & rising main, Rajkot', 'RJT'],
            ['PRJ-NSK', 'Commercial complex, Nashik', 'NSK'],
        ] as [$code, $name, $site]) {
            $this->centres[$code] = CostCenter::query()->create(['code' => $code, 'name' => $name, 'location_id' => $this->sites[$site]->id]);
        }

        Auth::forgetUser();
    }

    /**
     * Material constants per unit of BOQ work (a bill of materials per BOQ item): what one m³ of RCC, one tonne of reinforcement, 100 m² of plaster… takes, with
     * the usual wastage. Made by Planning, approved by the administrator.
     */
    private function billsOfMaterials(): void
    {
        // [code, BOQ item, output quantity, [[material, quantity per output (base units), wastage %]], remarks]
        $bills = [
            ['BOM-RCC25', 'BOQ-RCC25', '1', [['CEM-OPC53', '8', '2'], ['AGG-MSAND', '0.45', '5'], ['AGG-20MM', '0.56', '3'], ['AGG-10MM', '0.28', '3'], ['CEM-ADMX', '2', '0']], 'M25 design mix (site batching plant): 400 kg cement per m³'],
            ['BOM-RCC25R', 'BOQ-RCC25R', '1', [['CEM-RMC25', '1', '2']], 'Ready-mix M25; 2 % for spillage and over-break'],
            ['BOM-REINF', 'BOQ-REINF', '1', [['STL-TMT08', '250', '3'], ['STL-TMT10', '300', '3'], ['STL-TMT12', '300', '3'], ['STL-TMT16', '150', '3'], ['STL-BW18', '9', '0'], ['SHT-CVRBLK', '45', '5']], 'Typical slab-and-beam mix of diameters; binding wire 9 kg per tonne'],
            ['BOM-BRK230', 'BOQ-BRK230', '4', [['MAS-BRICK', '2000', '5'], ['CEM-PPC', '5', '2'], ['AGG-MSAND', '1.2', '5']], '500 bricks and 0.25 m³ of CM 1:6 per m³ of masonry'],
            ['BOM-AAC200', 'BOQ-AAC200', '3', [['MAS-AAC', '125', '3'], ['MAS-JMORT', '2', '0']], '41.7 blocks per m³; one bag of jointing mortar per 1.5 m³'],
            ['BOM-PLST12', 'BOQ-PLST12', '100', [['CEM-PPC', '9', '2'], ['AGG-MSAND', '1.3', '5']], '12 mm CM 1:4: 9 bags of cement per 100 m²'],
            ['BOM-PCC15', 'BOQ-PCC15', '1', [['CEM-PPC', '6', '2'], ['AGG-MSAND', '0.47', '5'], ['AGG-20MM', '0.88', '3']], 'PCC 1:2:4 nominal mix'],
            ['BOM-DI200', 'BOQ-DI200', '11', [['PLB-DI200', '2', '0']], 'Two 5.5 m pipes per 11 m of rising main'],
        ];

        $this->at($this->today->subDays(75)->setTime(11, 0), function () use ($bills) {
            foreach ($bills as [$code, $boq, $output, $components, $remarks]) {
                $bom = app(BomService::class)->create([
                    'code' => $code, 'item_id' => (string) $this->item($boq)->id, 'output_quantity' => $output, 'remarks' => $remarks,
                    'items' => array_map(fn (array $c) => ['item_id' => (string) $this->item($c[0])->id, 'quantity' => $c[1], 'scrap_percent' => $c[2]], $components),
                ], $this->people['planning']);
                app(ApprovalService::class)->submit($bom, $this->people['planning']);
                app(ApprovalService::class)->approve($bom->fresh(), $this->people['admin'], 'Constants checked against the mix design and IS 456');
                $this->boms[$code] = $bom->fresh();
            }
        });
    }

    // ---- plant & machinery -------------------------------------------------------------------------------------------------

    private function plantAndMachinery(): void
    {
        $plant = $this->people['plant'];

        $this->at($this->today->subDays(80)->setTime(10, 0), function () use ($plant) {
            $assets = app(AssetService::class);

            // [code, name, branch, category, make / model, criticality, installed]
            foreach ([
                ['BP-01', 'Concrete Batching Plant 30 m³/h', 'SHL', 'machine', 'Stationary twin-shaft, 30 m³/h', 'high', '2025-09-20'],
                ['TC-01', 'Tower Crane 6 t – Tower A', 'SHL', 'machine', 'Top-slewing, 50 m jib', 'high', '2025-10-05'],
                ['CP-01', 'Concrete Pump (trailer) 45 m³/h', 'SHL', 'machine', 'Trailer pump, 45 m³/h', 'high', '2025-11-12'],
                ['TM-01', 'Transit Mixer 7 m³ – GJ01CX4521', 'SHL', 'vehicle', '7 m³ drum on 6×4 chassis', 'medium', '2024-02-10'],
                ['TM-02', 'Transit Mixer 7 m³ – GJ01CX4522', 'SHL', 'vehicle', '7 m³ drum on 6×4 chassis', 'medium', '2024-02-10'],
                ['HO-01', 'Material Hoist 1 t – Tower B', 'SHL', 'machine', 'Rack-and-pinion, 1 t', 'medium', '2026-01-15'],
                ['BB-01', 'Bar Bending Machine 32 mm', 'SHL', 'machine', 'Up to 32 mm TMT', 'low', '2025-09-25'],
                ['DG-01', 'DG Set 125 kVA (silent)', 'VDR', 'machine', '125 kVA, acoustic enclosure', 'medium', '2026-07-28'],
                ['BL-01', 'Backhoe Loader – GJ03DT8810', 'RJT', 'vehicle', '76 hp backhoe loader', 'medium', '2023-06-01'],
            ] as [$code, $name, $site, $category, $model, $criticality, $installed]) {
                $assets->create([
                    'code' => $code, 'name' => $name, 'location_id' => (string) $this->sites[$site]->id, 'category' => $category, 'make_model' => $model, 'serial_no' => 'VKI-'.$code,
                    'installed_on' => $installed, 'criticality' => $criticality, 'cost_center_id' => (string) $this->centres['PLANT']->id, 'remarks' => '',
                ], $plant);
            }

            $plans = app(MaintenancePlanService::class);
            $asset = fn (string $code) => (string) Asset::query()->where('code', $code)->value('id');

            // [code, asset, name, checklist, every, unit, lead days, hours, next due in days]
            foreach ([
                ['PM-BP-01', 'BP-01', 'Weekly greasing and weigh-batcher check', "Grease all bearings and the skip hoist\nCheck mixer liners and arms\nCalibrate the cement and water weigh batchers\nClean the mixer drum", 1, 'weeks', 2, '3', 1],
                ['PM-TC-01', 'TC-01', 'Monthly tower crane inspection (statutory)', "Inspect the wire rope and terminations\nTest the limit switches and the overload cut-out\nCheck brakes and slewing ring bolts\nRecord in the crane log book", 1, 'months', 5, '4', 4],
                ['PM-DG-01', 'DG-01', 'DG set service (every 250 hours)', "Change engine oil and filters\nCheck coolant, belts and battery\nLoad test for 30 minutes", 1, 'months', 5, '3', 9],
                ['PM-TM-01', 'TM-01', 'Transit mixer monthly service', "Check drum rollers and the hydraulic pump\nGrease the drum and the chassis\nCheck tyres and brakes", 1, 'months', 3, '3', 1],
            ] as [$code, $assetCode, $name, $checklist, $every, $unitName, $lead, $hours, $dueIn]) {
                $plans->create([
                    'code' => $code, 'asset_id' => $asset($assetCode), 'name' => $name, 'checklist' => $checklist, 'every_n' => (string) $every, 'unit' => $unitName,
                    'lead_days' => (string) $lead, 'estimated_hours' => $hours, 'next_due_on' => $this->today->addDays($dueIn)->toDateString(),
                ], $plant);
            }
        });
    }

    // ---- procurement and stock ---------------------------------------------------------------------------------------------

    private function procurement(): void
    {
        // An old lot of PPC cement at the central store: part went to Vadodara, the rest set hard in the monsoon and was scrapped; Vadodara's last 20 bags expired.
        $this->order('P0', 110, 'AHD', 'cement', [['CEM-PPC', 'BAG', '150', '305']], 4, 'approved');
        $this->receive('P0', 108, '10:00', 'SAC/26-27/0412', [0 => ['accepted' => '150', 'batch' => 'PPC-SA-2608', 'mfg' => 5]]);
        $this->move(95, '11:00', 'AHD', 'VDR', ['CEM-PPC' => '100'], 'Cement for site mobilisation – stores shed and site office');
        $this->on(34, '12:00', function () {
            $batch = Batch::query()->where('batch_no', 'PPC-SA-2608')->firstOrFail();
            app(StockService::class)->scrap($this->item('CEM-PPC'), $this->sites['AHD']->id, '50', $batch, 'Set hard after monsoon seepage in the central store (bay 2)', $this->people['store']);
        });

        // Central store: the cement, steel and hardware lots that feed the sites
        $this->order('PA', 62, 'AHD', 'cement', [['CEM-OPC53', 'BAG', '1200', '330'], ['CEM-PPC', 'BAG', '800', '310'], ['CEM-ADMX', 'LTR', '600', '92']], 5, 'approved');
        $this->receive('PA', 58, '10:00', 'SAC/26-27/0688', [
            0 => ['accepted' => '1200', 'batch' => 'OPC-SA-2639', 'mfg' => 6],
            1 => ['accepted' => '790', 'rejected' => '10', 'reason' => 'Lumps – bags set in transit (tarpaulin torn)', 'batch' => 'PPC-SA-2639', 'mfg' => 5],
            2 => ['accepted' => '600'],
        ]);
        $this->move(55, '11:00', 'AHD', 'SHL', ['CEM-OPC53' => '600', 'CEM-ADMX' => '400'], 'Tower A slab cycle – cement and admixture');
        $this->order('PB', 55, 'AHD', 'steel', [['STL-TMT08', 'TON', '4', '56500'], ['STL-TMT10', 'TON', '6', '56200'], ['STL-TMT12', 'TON', '8', '55900'], ['STL-TMT16', 'TON', '5', '55600'], ['STL-BW18', 'KG', '400', '74']], 5, 'approved');
        $this->receive('PB', 50, '10:30', 'GIT/2627/1143', [
            0 => ['accepted' => '4'], 1 => ['accepted' => '6'], 2 => ['accepted' => '8'],
            3 => ['accepted' => '4.8', 'rejected' => '0.2', 'reason' => 'Bars with heavy rust and pitting'], 4 => ['accepted' => '400'],
        ]);
        $this->move(48, '12:00', 'AHD', 'SHL', ['STL-TMT08' => '2500', 'STL-TMT10' => '3500', 'STL-TMT12' => '3500', 'STL-TMT16' => '2000', 'STL-BW18' => '150'], 'Reinforcement for Tower A, floors 6 and 7');
        $this->order('PC', 46, 'AHD', 'hardware', [
            ['SHT-PLY12', 'NOS', '120', '1380'], ['SHT-PROP', 'NOS', '200', '1580'], ['SHT-OIL', 'LTR', '200', '82'], ['SHT-CVRBLK', 'NOS', '8000', '3.20'], ['SAF-HELMET', 'NOS', '150', '135'],
            ['SAF-SHOES', 'PAIR', '100', '650'], ['SAF-HARNESS', 'NOS', '25', '1780'], ['POL-HYDOIL', 'LTR', '210', '158'], ['POL-GREASE', 'KG', '50', '198'],
        ], 5, 'approved');
        $this->receive('PC', 44, '11:00', 'MHS/0931', [0 => ['accepted' => '120'], 1 => ['accepted' => '150'], 2 => ['accepted' => '200'], 3 => ['accepted' => '8000'], 4 => ['accepted' => '150'],
            5 => ['accepted' => '100'], 6 => ['accepted' => '25'], 7 => ['accepted' => '210'], 8 => ['accepted' => '50']]);
        $this->move(43, '12:00', 'AHD', 'SHL', ['SHT-PLY12' => '60', 'SHT-PROP' => '80', 'SHT-OIL' => '80', 'SHT-CVRBLK' => '3000', 'SAF-HELMET' => '50', 'SAF-SHOES' => '40', 'SAF-HARNESS' => '10', 'POL-HYDOIL' => '60', 'POL-GREASE' => '15'], 'Formwork, PPE and lubricants for Tower A and B');
        $this->order('SQ1', 45, 'SHL', 'quarry', [['AGG-MSAND', 'CUM', '60', '1050'], ['AGG-20MM', 'CUM', '70', '980'], ['AGG-10MM', 'CUM', '35', '1050']], 3, 'approved');
        $this->receive('SQ1', 42, '15:00', 'NSA/26-27/3321', [0 => ['accepted' => '60'], 1 => ['accepted' => '70'], 2 => ['accepted' => '35']]);
        $this->move(35, '11:00', 'AHD', 'SHL', ['CEM-OPC53' => '400'], 'Tower A 7th floor columns');
        $this->move(32, '12:00', 'AHD', 'SHL', ['STL-TMT08' => '1300', 'STL-TMT10' => '2000', 'STL-TMT12' => '2000', 'STL-TMT16' => '500', 'STL-BW18' => '50'], 'Balance reinforcement for Tower A, floor 7');
        $this->move(31, '10:00', 'AHD', 'SND', ['CEM-PPC' => '300'], 'Cement for internal plaster, admin block');
        $this->move(27, '10:00', 'AHD', 'VDR', ['SHT-CVRBLK' => '600', 'SAF-HELMET' => '40', 'SAF-SHOES' => '30'], 'Cover blocks and PPE for Block A');
        $this->move(26, '10:00', 'AHD', 'VDR', ['CEM-PPC' => '200'], 'Cement for first-floor brick masonry');
        $this->move(26, '11:00', 'AHD', 'SND', ['SAF-HELMET' => '30', 'SAF-SHOES' => '20', 'SAF-HARNESS' => '6'], 'PPE for the warehouse roofing crew');

        // Rajkot: DI pipes for the rising main (two cracked pipes rejected and sent back), GSB for the trench
        $this->order('RJ1', 40, 'RJT', 'pipes', [['PLB-DI200', 'NOS', '120', '13800']], 7, 'approved', "Delivery to the Rajkot site in two trucks; third-party inspection at the works.\nPayment 45 days from receipt of material and invoice.\nRates are before GST.");
        $this->receive('RJ1', 34, '10:00', 'JPF/26-27/0577', [0 => ['accepted' => '118', 'rejected' => '2', 'reason' => 'Cracked socket and damaged cement lining']]);
        $this->purchaseReturn('RJ1#34', 32, 'Two DI pipes rejected at unloading: cracked socket and damaged lining', 'GJ03BW2211', '2');
        $this->order('RJ3', 26, 'RJT', 'quarry', [['AGG-GSB', 'CUM', '300', '780']], 3, 'approved');
        $this->receive('RJ3', 23, '15:00', 'NSA/26-27/3518', [0 => ['accepted' => '300']]);

        // Vadodara: bricks (broken ones sent back on a debit note), sand, steel (an order cancelled when the supplier would not hold the rate)
        $this->order('V1', 36, 'VDR', 'bricks', [['MAS-BRICK', 'NOS', '40000', '7.80']], 3, 'approved');
        $this->receive('V1', 33, '10:00', 'SBA/1462', [0 => ['accepted' => '39200', 'rejected' => '800', 'reason' => 'Broken and under-burnt bricks']]);
        $this->purchaseReturn('V1#33', 31, '800 broken / under-burnt bricks rejected at the Vadodara gate', 'GJ06AX4410', '800');
        $this->order('VQ', 35, 'VDR', 'quarry', [['AGG-MSAND', 'CUM', '60', '1050'], ['AGG-20MM', 'CUM', '30', '980']], 3, 'approved');
        $this->receive('VQ', 32, '15:00', 'NSA/26-27/3402', [0 => ['accepted' => '60'], 1 => ['accepted' => '30']]);
        $this->order('VX', 34, 'VDR', 'steel2', [['STL-TMT12', 'TON', '3', '56900']], 4, 'approved');
        $this->on(33, '12:00', fn () => app(PurchaseOrderService::class)->cancel($this->orders['VX']->fresh(), 'The supplier would not hold the quoted rate; ordered from Gujarat Ispat instead', $this->people['procurement']));
        $this->order('V2', 33, 'VDR', 'steel', [['STL-TMT08', 'TON', '3', '56400'], ['STL-TMT10', 'TON', '3.5', '56100'], ['STL-TMT12', 'TON', '3.5', '55800'], ['STL-TMT16', 'TON', '1.6', '55500'], ['STL-BW18', 'KG', '120', '74']], 4, 'approved');
        $this->receive('V2', 28, '10:00', 'GIT/2627/1302', [0 => ['accepted' => '3'], 1 => ['accepted' => '3.5'], 2 => ['accepted' => '3.5'], 3 => ['accepted' => '1.6'], 4 => ['accepted' => '120']]);
        $this->requisition('R6', 26, 'VDR', 4, 'Bricks for Block A first-floor masonry', [['MAS-BRICK', 'NOS', '40000']], 'approved');
        $this->order('V3', 24, 'VDR', 'bricks', [['MAS-BRICK', 'NOS', '40000', '7.80', 'R6:0']], 3, 'approved');
        $this->receive('V3', 21, '10:00', 'SBA/1571', [0 => ['accepted' => '40000']]);

        // Sanand: ready-mix concrete delivered pour by pour, sand for plaster
        $this->order('D1', 30, 'SND', 'rmc2', [['CEM-RMC25', 'CUM', '180', '4950']], 24, 'approved', "Pump placement included; slump 100 ± 25 mm at site.\nCube moulds and 28-day cube tests by the supplier, witnessed by our QA.\nPayment 30 days from each monthly invoice.\nRates are before GST.");
        $this->receive('D1', 27, '08:30', 'URM/DC/7781-7790', [0 => ['accepted' => '60']]);
        $this->receive('D1', 15, '08:30', 'URM/DC/8102-8110', [0 => ['accepted' => '58']]);
        $this->receive('D1', 6, '08:30', 'URM/DC/8395-8404', [0 => ['accepted' => '62']]);
        $this->order('DQ', 20, 'SND', 'quarry', [['AGG-MSAND', 'CUM', '40', '1050']], 3, 'approved');
        $this->receive('DQ', 17, '15:00', 'NSA/26-27/3611', [0 => ['accepted' => '40']]);

        // Shela: indent → quotations from two cement dealers → the cheaper one ordered
        $this->requisition('R1', 30, 'SHL', 10, 'OPC cement for Tower A, floors 6 and 7 (slab cycle)', [['CEM-OPC53', 'BAG', '1000']], 'approved');
        $this->on(29, '11:00', function () {
            $rfqs = app(RfqService::class);
            $start = $rfqs->fromRequisition((int) $this->requisitions['R1']->id, $this->people['procurement']) ?? throw new \RuntimeException('Nothing open on R1.');
            $rfq = $rfqs->create([
                'location_id' => (string) $this->sites['SHL']->id, 'reply_by' => now()->copy()->addDays(2)->toDateString(), 'needed_by' => $start['needed_by'],
                'purchase_requisition_id' => (string) $this->requisitions['R1']->id, 'terms' => 'Delivery to the Shela site in 2 lots. Week of manufacture not older than 2 weeks. Prices before GST.',
                'items' => $start['rows'], 'suppliers' => [(string) $this->ledgers['cement']->id, (string) $this->ledgers['cement2']->id],
            ], $this->people['procurement']);
            $rfqs->send($rfq, $this->people['procurement']);
            $this->rfqs['C1'] = $rfq;
        });
        $this->on(27, '12:00', function () {
            $rfq = $this->rfqs['C1'];
            $asked = $rfq->suppliers()->get()->keyBy('supplier_ledger_id');
            $line = $rfq->items()->firstOrFail()->id;
            app(RfqService::class)->recordQuote($rfq->fresh(), (int) $asked[$this->ledgers['cement']->id]->id, ['quote_reference' => 'SAC/Q/1182', 'valid_until' => now()->copy()->addDays(15)->toDateString(), 'payment_terms' => '45 days', 'lines' => [$line => ['rate' => '328', 'lead_time_days' => '4']]], $this->people['procurement']);
            app(RfqService::class)->recordQuote($rfq->fresh(), (int) $asked[$this->ledgers['cement2']->id]->id, ['quote_reference' => 'SCB/Q/0457', 'valid_until' => now()->copy()->addDays(10)->toDateString(), 'payment_terms' => '30 days', 'lines' => [$line => ['rate' => '322', 'lead_time_days' => '5']]], $this->people['procurement']);
        });
        $this->awarded('C1', 'S', 26, fn (Rfq $rfq) => [$rfq->items()->firstOrFail()->id => (string) $rfq->suppliers()->where('supplier_ledger_id', $this->ledgers['cement2']->id)->value('id')], []);
        $this->receive('S', 20, '09:00', 'SCB/26-27/0219', [0 => ['accepted' => '1000', 'batch' => 'OPC-SC-2647', 'mfg' => 4]]);

        // Shela: steel indent → two mills quoted → all lines from one (16 mm not the cheapest: one delivery, one set of test certificates)
        $this->requisition('R2', 34, 'SHL', 8, 'Reinforcement steel for Tower A, floors 6 and 7', [['STL-TMT08', 'TON', '3'], ['STL-TMT10', 'TON', '4'], ['STL-TMT12', 'TON', '6'], ['STL-TMT16', 'TON', '2']], 'approved');
        $this->on(33, '11:00', function () {
            $rfqs = app(RfqService::class);
            $start = $rfqs->fromRequisition((int) $this->requisitions['R2']->id, $this->people['procurement']) ?? throw new \RuntimeException('Nothing open on R2.');
            $rfq = $rfqs->create([
                'location_id' => (string) $this->sites['SHL']->id, 'reply_by' => now()->copy()->addDays(2)->toDateString(), 'needed_by' => $start['needed_by'],
                'purchase_requisition_id' => (string) $this->requisitions['R2']->id, 'terms' => 'Fe500D to IS 1786, mill TC with each lot. Delivery to Shela. Prices per tonne before GST.',
                'items' => $start['rows'], 'suppliers' => [(string) $this->ledgers['steel']->id, (string) $this->ledgers['steel2']->id],
            ], $this->people['procurement']);
            $rfqs->send($rfq, $this->people['procurement']);
            $this->rfqs['T1'] = $rfq;
        });
        $this->on(31, '12:00', function () {
            $rfq = $this->rfqs['T1'];
            $asked = $rfq->suppliers()->get()->keyBy('supplier_ledger_id');
            $lines = $rfq->items()->get()->keyBy('item_id');
            $prices = fn (array $rates, string $lead) => array_map(fn (string $rate) => ['rate' => $rate, 'lead_time_days' => $lead], array_combine(array_map(fn (string $code) => $lines[$this->item($code)->id]->id, array_keys($rates)), array_values($rates)));
            app(RfqService::class)->recordQuote($rfq->fresh(), (int) $asked[$this->ledgers['steel']->id]->id, ['quote_reference' => 'GIT/Q/2627/388', 'valid_until' => now()->copy()->addDays(7)->toDateString(), 'payment_terms' => '45 days',
                'lines' => $prices(['STL-TMT08' => '56400', 'STL-TMT10' => '56100', 'STL-TMT12' => '55800', 'STL-TMT16' => '55500'], '3')], $this->people['procurement']);
            app(RfqService::class)->recordQuote($rfq->fresh(), (int) $asked[$this->ledgers['steel2']->id]->id, ['quote_reference' => 'MSC/Q/1104', 'valid_until' => now()->copy()->addDays(7)->toDateString(), 'payment_terms' => '30 days',
                'lines' => $prices(['STL-TMT08' => '55900', 'STL-TMT10' => '55700', 'STL-TMT12' => '55500', 'STL-TMT16' => '55900'], '4')], $this->people['procurement']);
        });
        $this->awarded('T1', 'SS', 30, function (Rfq $rfq) {
            $mill = (string) $rfq->suppliers()->where('supplier_ledger_id', $this->ledgers['steel2']->id)->value('id');

            return $rfq->items()->pluck('id')->mapWithKeys(fn (int $id) => [$id => $mill])->all();
        }, fn (Rfq $rfq) => [$rfq->items()->where('item_id', $this->item('STL-TMT16')->id)->value('id') => 'One mill for the whole lot: a single delivery and one set of mill test certificates']);
        $this->receive('SS', 25, '10:00', 'MSC/GJ/2627/0884', [0 => ['accepted' => '3'], 1 => ['accepted' => '4'], 2 => ['accepted' => '4'], 3 => ['accepted' => '2']]);   // 2 t of 12 mm still due

        // Shela: quarry, AAC blocks (chipped blocks rejected), and the orders still moving through approval
        $this->order('SQ2', 22, 'SHL', 'quarry', [['AGG-MSAND', 'CUM', '40', '1050'], ['AGG-20MM', 'CUM', '50', '980'], ['AGG-10MM', 'CUM', '25', '1050']], 3, 'approved');
        $this->receive('SQ2', 19, '15:00', 'NSA/26-27/3577', [0 => ['accepted' => '40'], 1 => ['accepted' => '50'], 2 => ['accepted' => '25']]);
        $this->order('SA', 27, 'SHL', 'bricks', [['MAS-AAC', 'NOS', '5000', '58'], ['MAS-JMORT', 'BAG', '100', '280']], 3, 'approved');
        $this->receive('SA', 23, '10:00', 'SBA/1533', [0 => ['accepted' => '4880', 'rejected' => '120', 'reason' => 'Chipped edges / broken in unloading'], 1 => ['accepted' => '100']]);
        $this->requisition('R3', 14, 'SHL', 12, 'Finishing materials for Tower A – sample floor and first two floors', [['FIN-VT600', 'SQM', '1500'], ['FIN-PUTTY', 'BAG', '200'], ['FIN-WPC', 'LTR', '300']], 'approved');
        $this->order('SF', 12, 'SHL', 'finish', [['FIN-VT600', 'SQM', '1500', '480', 'R3:0'], ['FIN-PUTTY', 'BAG', '200', '640', 'R3:1'], ['FIN-WPC', 'LTR', '300', '115', 'R3:2']], 6, 'pending_l2');
        $this->requisition('R4', 10, 'SHL', 10, 'Plumbing and electrical first fix – Tower A', [['PLB-UPVC110', 'NOS', '300'], ['PLB-CPVC25', 'NOS', '600'], ['ELE-WIRE25', 'NOS', '220'], ['ELE-CND25', 'NOS', '1500']], 'approved');
        $this->order('SP', 8, 'SHL', 'pipes', [['PLB-UPVC110', 'NOS', '300', '1120', 'R4:0'], ['PLB-CPVC25', 'NOS', '600', '380', 'R4:1']], 7, 'pending_l1');
        $this->order('SE', 5, 'SHL', 'elec', [['ELE-WIRE25', 'NOS', '220', '2050', 'R4:2'], ['ELE-CND25', 'NOS', '1500', '74', 'R4:3']], 5, 'draft');

        // Rajkot: indent for the balance pipes; 60 arrived, 40 are late
        $this->requisition('R5', 20, 'RJT', 10, 'DI K7 200 mm pipes – balance length of the rising main (Ch 1+100 onwards)', [['PLB-DI200', 'NOS', '100']], 'approved');
        $this->order('RJ2', 18, 'RJT', 'pipes', [['PLB-DI200', 'NOS', '100', '13750', 'R5:0']], 10, 'approved');
        $this->receive('RJ2', 11, '10:00', 'JPF/26-27/0702', [0 => ['accepted' => '60']]);

        // Nashik: buys locally under its own (Maharashtra) GST registration
        $this->requisition('R7', 18, 'NSK', 4, 'Materials for footings F1–F24', [['CEM-PPC', 'BAG', '300'], ['AGG-MSAND', 'CUM', '30'], ['AGG-20MM', 'CUM', '40'], ['STL-TMT10', 'TON', '3'], ['STL-TMT12', 'TON', '5']], 'approved');
        $this->order('N', 16, 'NSK', 'nashik', [['CEM-PPC', 'BAG', '300', '315', 'R7:0'], ['AGG-MSAND', 'CUM', '30', '1150', 'R7:1'], ['AGG-20MM', 'CUM', '40', '1080', 'R7:2'], ['STL-TMT10', 'TON', '3', '57200', 'R7:3'], ['STL-TMT12', 'TON', '5', '56900', 'R7:4']], 3, 'approved');
        $this->receive('N', 13, '11:00', 'DBM/MH/26-27/1408', [0 => ['accepted' => '300', 'batch' => 'PPC-DB-2648', 'mfg' => 5], 1 => ['accepted' => '30'], 2 => ['accepted' => '40'], 3 => ['accepted' => '3'], 4 => ['accepted' => '5']]);

        // The balance props, delivered yesterday: the receipt waits for Billing
        $this->receive('PC', 1, '16:00', 'MHS/1187', [1 => ['accepted' => '50']], false);

        // Indents still open: Sanand's M30 (two RMC plants have quoted, the choice is pending), Rajkot's GSB (approved, nothing ordered yet),
        // Vadodara's AAC blocks (waiting for the MD), Shela's plywood (a draft)
        $this->requisition('R10', 4, 'SND', 6, 'RMC M30 for the warehouse floor slab (trimix)', [['CEM-RMC30', 'CUM', '220']], 'approved');
        $this->on(3, '11:00', function () {
            $rfqs = app(RfqService::class);
            $start = $rfqs->fromRequisition((int) $this->requisitions['R10']->id, $this->people['procurement']) ?? throw new \RuntimeException('Nothing open on R10.');
            $rfq = $rfqs->create([
                'location_id' => (string) $this->sites['SND']->id, 'reply_by' => now()->copy()->addDays(2)->toDateString(), 'needed_by' => $start['needed_by'],
                'purchase_requisition_id' => (string) $this->requisitions['R10']->id, 'terms' => 'M30 with 40 % GGBS allowed; boom pump included; pours of 60–80 m³ at night. Prices per m³ before GST.',
                'items' => $start['rows'], 'suppliers' => [(string) $this->ledgers['rmc']->id, (string) $this->ledgers['rmc2']->id],
            ], $this->people['procurement']);
            $rfqs->send($rfq, $this->people['procurement']);
            $this->rfqs['M1'] = $rfq;
        });
        $this->on(1, '12:00', function () {
            $rfq = $this->rfqs['M1'];
            $asked = $rfq->suppliers()->get()->keyBy('supplier_ledger_id');
            $line = $rfq->items()->firstOrFail()->id;
            app(RfqService::class)->recordQuote($rfq->fresh(), (int) $asked[$this->ledgers['rmc']->id]->id, ['quote_reference' => 'SRC/Q/26-27/219', 'valid_until' => now()->copy()->addDays(20)->toDateString(), 'payment_terms' => '30 days', 'lines' => [$line => ['rate' => '5380', 'lead_time_days' => '2', 'remarks' => 'Plant 34 km away']]], $this->people['procurement']);
            app(RfqService::class)->recordQuote($rfq->fresh(), (int) $asked[$this->ledgers['rmc2']->id]->id, ['quote_reference' => 'URM/Q/0613', 'valid_until' => now()->copy()->addDays(15)->toDateString(), 'payment_terms' => '30 days', 'lines' => [$line => ['rate' => '5450', 'lead_time_days' => '1', 'remarks' => 'Plant 6 km away; second pump on standby']]], $this->people['procurement']);
        });
        $this->requisition('R11', 6, 'RJT', 7, 'GSB for trench bedding, Ch 1+100 to 2+000', [['AGG-GSB', 'CUM', '250']], 'approved');
        $this->requisition('R8', 2, 'VDR', 10, 'AAC blocks for Block A second-floor partitions', [['MAS-AAC', 'NOS', '6000'], ['MAS-JMORT', 'BAG', '120']], 'pending', 'urgent');
        $this->requisition('R9', 1, 'SHL', 15, 'Shuttering plywood replacement for Tower B', [['SHT-PLY12', 'NOS', '80']], 'draft');
    }

    /** @var array<string, Rfq> */
    private array $rfqs = [];

    // ---- work packages (production orders) ----------------------------------------------------------------------------------

    private function workPackages(): void
    {
        $this->package('S1', 'SHL', 'BOM-RCC25', '190', 42, 5, 'Tower A – floors 6 and 7: columns, beams and slabs (site-batched M25)');
        $this->issue(40, '16:00', 'S1', ['CEM-OPC53' => '400', 'AGG-MSAND' => '22', 'AGG-20MM' => '27', 'AGG-10MM' => '13', 'CEM-ADMX' => '95']);
        $this->issue(28, '16:00', 'S1', ['CEM-OPC53' => '390', 'AGG-MSAND' => '21', 'AGG-20MM' => '26', 'AGG-10MM' => '13', 'CEM-ADMX' => '90']);
        $this->issue(15, '16:00', 'S1', ['CEM-OPC53' => '380', 'AGG-MSAND' => '21', 'AGG-20MM' => '26', 'AGG-10MM' => '13', 'CEM-ADMX' => '90']);
        $this->issue(4, '16:00', 'S1', ['CEM-OPC53' => '300', 'AGG-MSAND' => '16', 'AGG-20MM' => '20', 'AGG-10MM' => '10', 'CEM-ADMX' => '70']);

        $this->package('S2', 'SHL', 'BOM-REINF', '22', 43, 4, 'Tower A – floors 6 and 7: reinforcement');
        $this->issue(41, '15:00', 'S2', ['STL-TMT08' => '1800', 'STL-TMT10' => '2200', 'STL-TMT12' => '2200', 'STL-TMT16' => '1100', 'STL-BW18' => '60', 'SHT-CVRBLK' => '350']);
        $this->issue(29, '15:00', 'S2', ['STL-TMT08' => '1500', 'STL-TMT10' => '1800', 'STL-TMT12' => '1800', 'STL-TMT16' => '900', 'STL-BW18' => '55', 'SHT-CVRBLK' => '300']);
        $this->issue(16, '15:00', 'S2', ['STL-TMT08' => '2000', 'STL-TMT10' => '2400', 'STL-TMT12' => '2400', 'STL-TMT16' => '1000', 'STL-BW18' => '60', 'SHT-CVRBLK' => '300']);

        $this->package('S3', 'SHL', 'BOM-AAC200', '126', 23, 12, 'Tower B – floors 2 to 4: AAC block walls');
        $this->issue(21, '15:00', 'S3', ['MAS-AAC' => '2200', 'MAS-JMORT' => '35']);
        $this->issue(9, '15:00', 'S3', ['MAS-AAC' => '2000', 'MAS-JMORT' => '30']);

        $this->package('S4', 'SHL', 'BOM-RCC25', '92', -3, 12, 'Tower B – 8th floor slab and beams', release: false, createdDaysAgo: 2);

        $this->package('V1', 'VDR', 'BOM-BRK230', '160', 32, 10, 'Block A – ground and first floor brick masonry');
        $this->issue(30, '16:00', 'V1', ['MAS-BRICK' => '28000', 'CEM-PPC' => '80', 'AGG-MSAND' => '16']);
        $this->issue(18, '16:00', 'V1', ['MAS-BRICK' => '26000', 'CEM-PPC' => '70', 'AGG-MSAND' => '14']);
        $this->issue(6, '16:00', 'V1', ['MAS-BRICK' => '14000', 'CEM-PPC' => '40', 'AGG-MSAND' => '8']);

        $this->package('V2', 'VDR', 'BOM-REINF', '16', 27, 6, 'Block A – first floor slab and beams: reinforcement');
        $this->issue(25, '15:00', 'V2', ['STL-TMT08' => '1400', 'STL-TMT10' => '1700', 'STL-TMT12' => '1700', 'STL-TMT16' => '800', 'STL-BW18' => '50', 'SHT-CVRBLK' => '250']);
        $this->issue(12, '15:00', 'V2', ['STL-TMT08' => '1300', 'STL-TMT10' => '1500', 'STL-TMT12' => '1500', 'STL-TMT16' => '700', 'STL-BW18' => '45', 'SHT-CVRBLK' => '250']);

        $this->package('R1', 'RJT', 'BOM-DI200', '1100', 22, 20, 'Rising main DI K7 200 mm – Ch 0+000 to 1+100');
        $this->issue(20, '16:00', 'R1', ['PLB-DI200' => '60']);
        $this->issue(8, '16:00', 'R1', ['PLB-DI200' => '50']);

        $this->package('D1', 'SND', 'BOM-PLST12', '2400', 16, 8, 'Admin block – internal plaster, ground and first floor');
        $this->issue(14, '16:00', 'D1', ['CEM-PPC' => '90', 'AGG-MSAND' => '13']);
        $this->issue(5, '16:00', 'D1', ['CEM-PPC' => '70', 'AGG-MSAND' => '10']);

        $this->package('D2', 'SND', 'BOM-RCC25R', '175', 29, 2, 'Warehouse – plinth beams and floor slab (ready-mix)');
        $this->issue(27, '17:00', 'D2', ['CEM-RMC25' => '60']);
        $this->issue(15, '17:00', 'D2', ['CEM-RMC25' => '58']);
        $this->issue(6, '17:00', 'D2', ['CEM-RMC25' => '62']);

        $this->package('N1', 'NSK', 'BOM-PCC15', '38', 12, 3, 'Footings F1 to F24 – PCC M15 levelling course');
        $this->issue(10, '16:00', 'N1', ['CEM-PPC' => '110', 'AGG-MSAND' => '9', 'AGG-20MM' => '17']);
        $this->issue(3, '16:00', 'N1', ['CEM-PPC' => '100', 'AGG-MSAND' => '8', 'AGG-20MM' => '16']);
    }

    // ---- job work and breakdowns --------------------------------------------------------------------------------------------

    private function jobWorkAndBreakdowns(): void
    {
        // TMT 12 mm to the bar-bending yard, cut and bent to the bar bending schedule of Tower B, 5th floor
        $this->on(15, '10:00', function () {
            $this->jobWork = app(JobWorkService::class)->create([
                'location_id' => (string) $this->sites['SHL']->id, 'supplier_ledger_id' => (string) $this->ledgers['barbend']->id,
                'process' => 'Cutting and bending of TMT 12 mm to the BBS – Tower B, 5th floor slab', 'output_item_id' => (string) $this->item('STL-CBR')->id,
                'expected_quantity' => '2940', 'rate' => '2.75', 'order_date' => now()->toDateString(), 'expected_date' => now()->copy()->addDays(14)->toDateString(),
                'remarks' => 'BBS rev. 2 attached; return with bar marks tagged', 'lines' => [['item_id' => (string) $this->item('STL-TMT12')->id, 'planned_quantity' => '3000']],
            ], $this->people['procurement']);
        });
        $this->on(14, '15:00', fn () => $this->dispatchJobWork('2000', 'con-jw-1'));
        $this->on(6, '11:00', fn () => $this->dispatchJobWork('1000', 'con-jw-2'));
        $this->on(3, '16:00', function () {
            $order = $this->jobWork?->fresh() ?? throw new \RuntimeException('No job work order.');
            $line = $order->lines()->firstOrFail()->id;
            app(JobWorkService::class)->receive($order, ['good_quantity' => '1900', 'document_no' => 'OSB/DC/0458', 'wasted' => [$line => '25']], 'con-jw-recv-1', $this->people['store']);
        });

        // a transit mixer's drum pump failed and was repaired at site with oil from the site store; this morning the concrete pump stopped
        $this->on(12, '08:00', function () {
            $orders = app(MaintenanceOrderService::class);
            $plant = $this->people['plant'];
            $asset = Asset::query()->where('code', 'TM-01')->firstOrFail();
            Auth::setUser($plant);
            $order = $orders->create(['asset_id' => (string) $asset->id, 'type' => 'breakdown', 'priority' => 'high', 'title' => 'Drum hydraulic pump leaking – drum not rotating at full speed',
                'stopped_at' => now()->copy()->subHours(2)->format('Y-m-d\TH:i'), 'assigned_to' => (string) $plant->id,
                'checklist' => "Isolate and drain the hydraulic circuit\nReplace the pump shaft seal\nRefill hydraulic oil and bleed\nTest the drum at full load"], $plant);

            foreach ($order->tasks as $task) {
                $orders->tick($order->fresh(), $task->id, $plant);
            }

            $orders->issuePart($order->fresh(), $this->item('POL-HYDOIL')->id, null, '20', 'con-tm01-oil', $plant);
            $orders->issuePart($order->fresh(), $this->item('POL-GREASE')->id, null, '2', 'con-tm01-grease', $plant);
            $orders->logHours($order->fresh(), '5.5', now()->toDateString(), 'Seal replaced, oil refilled, tested with a full drum', 'con-tm01-hours', $plant);
            $this->breakdown = $order;
            Auth::forgetUser();
        });
        $this->on(12, '15:00', function () {
            Auth::setUser($this->people['plant']);
            app(MaintenanceOrderService::class)->complete($this->breakdown?->fresh() ?? throw new \RuntimeException('No breakdown order.'), 'Pump shaft seal replaced; drum tested at full load with 7 m³',
                now()->copy()->subMinutes(20)->format('Y-m-d\TH:i'), $this->people['plant']);
            Auth::forgetUser();
        });
        $this->on(0, '09:30', function () {
            $orders = app(MaintenanceOrderService::class);
            $asset = Asset::query()->where('code', 'CP-01')->firstOrFail();
            Auth::setUser($this->people['planning']);
            $order = $orders->create(['asset_id' => (string) $asset->id, 'type' => 'breakdown', 'priority' => 'high', 'title' => 'Hopper agitator not rotating – pour of Tower A 7th floor slab on hold',
                'stopped_at' => now()->copy()->subMinutes(40)->format('Y-m-d\TH:i'), 'description' => 'Agitator shaft jammed after the morning pour; hydraulic pressure normal',
                'checklist' => "Check the agitator shaft bearing\nInspect the hydraulic motor\nClear the hopper and test"], $this->people['planning']);
            Auth::setUser($this->people['plant']);
            $orders->assign($order, $this->people['plant']->id, $this->people['plant']);
            Auth::forgetUser();
        });
    }

    private function dispatchJobWork(string $quantity, string $key): void
    {
        $order = $this->jobWork?->fresh() ?? throw new \RuntimeException('No job work order.');
        app(JobWorkService::class)->dispatch($order, [$order->lines()->firstOrFail()->id => ['quantity' => $quantity]], $key, $this->people['store']);
    }

    // ---- quality -------------------------------------------------------------------------------------------------------------

    private function quality(): void
    {
        $qa = $this->people['qa'];
        $service = app(InspectionService::class);
        $plans = [];

        $this->at($this->today->subDays(60)->setTime(11, 0), function () use ($qa, &$plans) {
            Auth::setUser($qa);
            $plans['tmt'] = app(InspectionPlanService::class)->create([
                'code' => 'QP-TMT12-IN', 'name' => 'TMT Fe500D 12 mm – incoming inspection', 'item_id' => (string) $this->item('STL-TMT12')->id, 'stage' => 'incoming',
                'remarks' => 'One sample per 25 t per diameter (IS 1786); mill TC to be checked against the heat number',
                'items' => [
                    ['name' => 'Mill test certificate received and matches heat no.', 'kind' => 'check', 'unit_text' => '', 'min_value' => '', 'max_value' => '', 'is_critical' => true, 'method' => 'Document check'],
                    ['name' => 'Mass per metre', 'kind' => 'measure', 'unit_text' => 'kg/m', 'min_value' => '0.861', 'max_value' => '0.915', 'is_critical' => true, 'method' => 'Weigh a 1 m cut piece'],
                    ['name' => 'Bend and rebend test', 'kind' => 'check', 'unit_text' => '', 'min_value' => '', 'max_value' => '', 'is_critical' => true, 'method' => 'Site lab, IS 1599'],
                    ['name' => 'Free from rust, scale and cracks', 'kind' => 'check', 'unit_text' => '', 'min_value' => '', 'max_value' => '', 'is_critical' => false, 'method' => 'Visual'],
                ],
            ], $qa);
            $plans['cube'] = app(InspectionPlanService::class)->create([
                'code' => 'QP-CUBE-M25-7D', 'name' => 'Concrete cube test – M25 ready-mix (7 days)', 'item_id' => (string) $this->item('CEM-RMC25')->id, 'stage' => 'in_process',
                'remarks' => 'Six cubes per pour: three tested at 7 days (here), three at 28 days (IS 456 cl. 16); 7-day target about 65 % of fck',
                'items' => [
                    ['name' => 'Slump at site', 'kind' => 'measure', 'unit_text' => 'mm', 'min_value' => '75', 'max_value' => '125', 'is_critical' => false, 'method' => 'Slump cone'],
                    ['name' => '7-day mean compressive strength', 'kind' => 'measure', 'unit_text' => 'N/mm²', 'min_value' => '16.5', 'max_value' => '', 'is_critical' => true, 'method' => 'CTM, NABL lab'],
                    ['name' => 'Lowest individual cube (7 days)', 'kind' => 'measure', 'unit_text' => 'N/mm²', 'min_value' => '14', 'max_value' => '', 'is_critical' => true, 'method' => 'CTM, NABL lab'],
                ],
            ], $qa);

            foreach ($plans as $plan) {
                app(ApprovalService::class)->submit($plan, $qa);
                app(ApprovalService::class)->approve($plan->fresh(), $this->people['admin'], 'Acceptance criteria as per IS 1786 / IS 456');
            }
        });

        $fill = function ($inspection, array $values) use ($service, $qa) {
            $service->record($inspection->fresh(), $inspection->results()->get()->mapWithKeys(fn ($r) => [$r->id => $values[$r->name]])->all(), $qa);
            $service->complete($inspection->fresh(), $qa);
        };

        // incoming steel at Shela (from the mill) and Vadodara (from the trader)
        foreach ([[25, 'SHL', '4000', 'GRN – Mahalaxmi Steel, MSC/GJ/2627/0884', '0.884'], [28, 'VDR', '3500', 'GRN – Gujarat Ispat, GIT/2627/1302', '0.879']] as [$days, $site, $lot, $label, $mass]) {
            $this->at($this->today->subDays($days)->setTime(14, 0), function () use ($service, $qa, $plans, $fill, $site, $lot, $label, $mass) {
                Auth::setUser($qa);
                $inspection = $service->start(['inspection_plan_id' => (string) $plans['tmt']->id, 'location_id' => (string) $this->sites[$site]->id, 'lot_quantity' => $lot, 'source_label' => $label], $qa);
                $fill($inspection, ['Mill test certificate received and matches heat no.' => ['check' => 'pass'], 'Mass per metre' => ['value' => $mass], 'Bend and rebend test' => ['check' => 'pass'], 'Free from rust, scale and cracks' => ['check' => 'pass']]);
            });
        }

        // 7-day cubes of the Sanand ready-mix pours (the pours were 27, 15 and 6 days ago): pour 1 passes, pour 2 is low (core tests ordered), pour 3's are not due yet
        foreach ([[20, 'Pour 1 – plinth beams PB1–PB6 (60 m³)', '105', '22.4', '19.8', 'pass'], [8, 'Pour 2 – plinth beams PB7–PB12 (58 m³)', '95', '14.6', '12.9', 'fail'], [6, 'Pour 3 – floor slab bay 1 (62 m³)', '110', '', '', 'open']] as [$days, $label, $slump, $mean, $low, $result]) {
            $this->at($this->today->subDays($days)->setTime(12, 0), function () use ($service, $qa, $plans, $fill, $label, $slump, $mean, $low, $result) {
                Auth::setUser($qa);
                $inspection = $service->start(['inspection_plan_id' => (string) $plans['cube']->id, 'location_id' => (string) $this->sites['SND']->id, 'lot_quantity' => '30', 'source_label' => mb_substr($label, 0, 60)], $qa);

                if ($result === 'open') {
                    $service->record($inspection->fresh(), $inspection->results()->get()->filter(fn ($r) => $r->name === 'Slump at site')->mapWithKeys(fn ($r) => [$r->id => ['value' => $slump]])->all(), $qa);

                    return;   // cubes cast; the 7-day results are not due yet
                }

                $fill($inspection, ['Slump at site' => ['value' => $slump], '7-day mean compressive strength' => ['value' => $mean], 'Lowest individual cube (7 days)' => ['value' => $low]]);

                if ($result === 'fail') {
                    $service->decide($inspection->fresh(), 'reject', '7-day mean 14.6 N/mm² against 16.5 expected; lowest cube 12.9', $qa);
                    $ncr = NonConformance::query()->where('inspection_id', $inspection->id)->firstOrFail();
                    app(NonConformanceService::class)->disposition($ncr, 'rework', 'Core tests on PB7–PB12 by the NABL lab; jacketing of any beam below 0.85 fck as the structural consultant advises', $qa);
                }
            });
        }

        Auth::forgetUser();
    }

    // ---- tenders and client work orders ----------------------------------------------------------------------------------------

    private function tenders(): void
    {
        // [site, buyer ledger key ('' = named only), buyer name, buyer type, portal, reference, title, department, found days ago, closes days after found,
        //  BOQ [[item, quantity, rate]], EMD, EMD mode, fee, target, award [work order no., months to complete, PBG %] | null]
        $plan = [
            ['SHL', 'aakruti', 'Aakruti Landmark LLP – Projects', 'other', 'email', 'ALL/AH/ENQ/2025/04', 'Civil and finishing works for Aakruti Heights – Towers A & B (2B + G + 14), Shela', 'Projects', 430, 21,
                [['BOQ-EXC', '6500', '260'], ['BOQ-PCC15', '450', '5600'], ['BOQ-RCC25', '7800', '8200'], ['BOQ-REINF', '980', '74500'], ['BOQ-AAC200', '3900', '6100'], ['BOQ-PLST12', '105000', '310'], ['BOQ-VTFLR', '42000', '1050'], ['BOQ-WPTER', '3600', '690'], ['BOQ-EXTPNT', '38000', '175']],
                '', '', '', 'won', ['ALL/AH/WO/2025/017', 24, null]],
            ['SND', 'medivista', 'Medivista Pharma Pvt Ltd – Engineering', 'other', 'email', 'MPPL/ENG/RFQ/25-26/112', 'Civil works for the finished-goods warehouse and admin block, Sanand GIDC', 'Engineering', 300, 18,
                [['BOQ-EXC', '3200', '270'], ['BOQ-PCC15', '380', '5650'], ['BOQ-RCC25R', '1650', '8600'], ['BOQ-REINF', '165', '75000'], ['BOQ-BRK230', '420', '6300'], ['BOQ-PLST12', '9800', '320'], ['BOQ-VTFLR', '2400', '1080'], ['BOQ-WPTER', '1200', '700']],
                '', '', '', 'won', ['MPPL/WO/25-26/0387', 14, null]],
            ['VDR', 'pwd', 'Executive Engineer, PWD (Buildings) Division, Vadodara', 'other', 'state', 'PWD/VDR/B/2026-27/014', 'Construction of a 100-bed district hospital block (G + 4) – civil, plumbing and finishing works', 'Buildings Division', 170, 21,
                [['BOQ-EXC', '4200', '285'], ['BOQ-PCC15', '380', '5850'], ['BOQ-RCC25', '3150', '8900'], ['BOQ-REINF', '410', '78500'], ['BOQ-BRK230', '1850', '6400'], ['BOQ-PLST12', '21000', '340'], ['BOQ-VTFLR', '8500', '1150'], ['BOQ-WPTER', '2400', '720'], ['BOQ-EXTPNT', '26000', '185']],
                '990000', 'bg', '5900', 'won', ['EE/PWD(B)/VDR/WO/118/2026-27', 18, 5]],
            ['RJT', 'water', 'Executive Engineer, Water Supply Division, Rajkot', 'other', 'state', 'WSD/RJT/2026-27/T-09', 'Construction of a 10 lakh litre elevated service reservoir with a 4.2 km DI rising main', 'Water Supply Division', 140, 21,
                [['BOQ-EXC', '9800', '240'], ['BOQ-GSB', '2600', '1150'], ['BOQ-DI200', '4200', '3450'], ['BOQ-PCC15', '260', '5700'], ['BOQ-RCC25', '980', '9400'], ['BOQ-REINF', '128', '79000'], ['BOQ-WPTER', '900', '750']],
                '415000', 'online', '3540', 'won', ['WSD/RJT/WO/2026-27/052', 15, 5]],
            ['NSK', 'godavari', 'Godavari Realty Developers Pvt Ltd', 'other', 'email', 'GRD/NSK/CC/2026/03', 'Construction of a G + 5 commercial complex (shell and core), College Road, Nashik', 'Projects', 95, 14,
                [['BOQ-EXC', '5400', '250'], ['BOQ-PCC15', '520', '5700'], ['BOQ-RCC25', '4600', '8700'], ['BOQ-REINF', '560', '76000'], ['BOQ-AAC200', '1900', '6200'], ['BOQ-PLST12', '38000', '320'], ['BOQ-VTFLR', '14000', '1100'], ['BOQ-EXTPNT', '15000', '180']],
                '', '', '', 'won', ['GRD/WO/2026-27/009', 20, null]],
            ['AHD', '', 'Chief Fire Officer, Municipal Corporation, Gandhinagar', 'municipal', 'state', 'GMC/FIRE/2026-27/07', 'Construction of a fire station with staff quarters, Sector 30, Gandhinagar', 'Fire & Emergency Services', 60, 21,
                [['BOQ-EXC', '2400', '280'], ['BOQ-PCC15', '210', '5800'], ['BOQ-RCC25', '1850', '9000'], ['BOQ-REINF', '230', '78000'], ['BOQ-BRK230', '760', '6500'], ['BOQ-PLST12', '12500', '335'], ['BOQ-VTFLR', '4200', '1150'], ['BOQ-WPTER', '1100', '720']],
                '620000', 'bg', '5900', 'lost', null],
            ['SND', '', 'Chief Officer, Nagarpalika, Sanand', 'municipal', 'state', 'SNP/CH/2026/02', 'Construction of a community hall with basement parking', 'Engineering', 30, 14,
                [['BOQ-EXC', '1800', '275'], ['BOQ-PCC15', '120', '5750'], ['BOQ-RCC25', '640', '9100'], ['BOQ-REINF', '78', '78500'], ['BOQ-BRK230', '420', '6450'], ['BOQ-PLST12', '6800', '330']],
                '190000', 'online', '2360', 'technical', null],
            ['VDR', '', 'Executive Engineer, District Panchayat (Health), Anand', 'other', 'state', 'DP/ANAND/PHC/2026-27/03', 'Construction of a primary health centre with staff quarters, Anand', 'Health Division', 14, 11,
                [['BOQ-EXC', '1100', '280'], ['BOQ-PCC15', '95', '5800'], ['BOQ-RCC25', '520', '9050'], ['BOQ-REINF', '62', '78500'], ['BOQ-BRK230', '380', '6400'], ['BOQ-PLST12', '5200', '335'], ['BOQ-VTFLR', '1600', '1150']],
                '280000', 'bg', '2950', 'submitted', null],
            ['AHD', '', 'Principal, Government Polytechnic, Mehsana', 'other', 'state', 'GP/MSN/HST/2026/01', 'Construction of a 200-bed boys hostel (G + 3), Government Polytechnic, Mehsana', 'Education Department', 6, 15,
                [['BOQ-EXC', '3100', '270'], ['BOQ-PCC15', '260', '5750'], ['BOQ-RCC25', '2200', '9000'], ['BOQ-REINF', '265', '78000'], ['BOQ-AAC200', '1450', '6250'], ['BOQ-PLST12', '24000', '330'], ['BOQ-VTFLR', '7200', '1120'], ['BOQ-WPTER', '1500', '710']],
                '750000', 'bg', '5900', 'preparing', null],
            ['RJT', '', 'Chief Officer, Nagarpalika, Morbi', 'municipal', 'state', 'MNP/WS/2026-27/11', 'Underground sump (15 lakh litres) and pump house, Morbi', 'Water Works', 2, 18,
                [['BOQ-EXC', '2600', '255'], ['BOQ-PCC15', '140', '5700'], ['BOQ-RCC25', '780', '9300'], ['BOQ-REINF', '92', '79000'], ['BOQ-WPTER', '1300', '740']],
                '110000', 'online', '1770', 'identified', null],
        ];

        foreach ($plan as $n => [$site, $buyerKey, $buyerName, $buyerType, $portal, $reference, $title, $department, $foundAgo, $closesAfter, $boq, $emd, $emdMode, $fee, $target, $award]) {
            $found = $this->today->subDays($foundAgo)->setTime(10, 0);
            $due = $found->addDays($closesAfter)->setTime(15, 0);
            $input = [
                'location_id' => (string) $this->sites[$site]->id, 'portal' => $portal, 'reference_no' => $reference, 'buyer_type' => $buyerType,
                'buyer_ledger_id' => $buyerKey === '' ? '' : (string) $this->ledgers[$buyerKey]->id, 'buyer_name' => $buyerName, 'department' => $department,
                'buyer_city' => $this->sites[$site]->city, 'place_of_supply' => (string) $this->sites[$site]->state_code, 'title' => $title, 'owner_id' => (string) $this->people['planning']->id,
                'estimated_value' => (string) array_sum(array_map(fn (array $l) => (int) bcmul($l[1], $l[2], 0), $boq)), 'emd_amount' => $emd, 'emd_mode' => $emdMode, 'tender_fee' => $fee,
                'scope' => 'Works as per the tender drawings, specifications and BOQ; materials, labour, plant and supervision by the contractor; defects liability period 12 months.',
                'published_on' => $found->subDay()->toDateString(), 'prebid_at' => $found->addDays(3)->setTime(11, 0)->format('Y-m-d\TH:i'), 'due_at' => $due->format('Y-m-d\TH:i'),
                'opens_at' => $due->addDay()->setTime(11, 0)->format('Y-m-d\TH:i'),
                'items' => array_map(fn (array $l) => ['item_id' => (string) $this->item($l[0])->id, 'unit_id' => (string) $this->item($l[0])->base_unit_id, 'quantity' => $l[1], 'rate' => $l[2],
                    'make_model' => '', 'specification' => 'As per the tender specifications and drawings'], $boq),
            ];

            $this->tender($input, $target, $found, $due, $award, $buyerKey !== '' && $portal === 'email', $n);
        }
    }

    /**
     * Take one tender through its story up to `$target`.
     *
     * @param  array<string, mixed>  $input
     * @param  array{0: string, 1: int, 2: int|null}|null  $award
     */
    private function tender(array $input, string $target, CarbonImmutable $found, CarbonImmutable $due, ?array $award, bool $private, int $n): void
    {
        $service = app(TenderService::class);
        $planning = $this->people['planning'];
        $billing = $this->people['billing'];
        $md = $this->people['md'];

        $tender = $this->at($found, fn () => $service->create($input, $planning));

        // the standard checklist is a medical-equipment one: its product papers do not apply to works; the works papers are added
        $this->at($found->addMinutes(20), function () use ($service, $tender, $planning, $private) {
            foreach ($tender->fresh()->checklist as $paper) {
                if (in_array($paper->name, self::NOT_FOR_WORKS, true)) {
                    $service->setRequired($tender->fresh(), $paper->id, false, $planning);
                }
            }

            $papers = $private
                ? ['Company profile and list of completed projects', 'Technical proposal and method statement', 'Construction programme (bar chart)', 'Signed BOQ with rates and taxes']
                : ['Contractor registration certificate (R&B, Class AA)', 'Similar work completion certificates (last 7 years)', 'Bank solvency certificate', 'Bid capacity statement (CA certified)',
                    'List of key plant and machinery owned', 'Key technical staff with qualifications'];

            foreach ($papers as $name) {
                $service->addPaper($tender->fresh(), $name, true, $planning);
            }
        });

        if ($target === 'identified') {
            return;
        }

        $this->at($found->addDay(), fn () => $service->move($tender->fresh(), TenderStage::Preparing, ['note' => 'Go: site visited, BOQ priced from our rate analysis'], $planning));

        $this->at($found->addDays(2)->setTime(12, 0), function () use ($service, $tender, $planning, $billing, $target) {
            foreach ($tender->fresh()->checklist as $k => $paper) {
                if ($paper->required && ($target !== 'preparing' || $k % 2 === 0)) {
                    $service->tick($tender->fresh(), $paper->id, true, $planning);
                }
            }

            $fresh = $tender->fresh();

            if ($fresh->emd_state === 'to_pay' && $target !== 'preparing') {
                $service->recordEmd($fresh, 'paid', [
                    'on' => now()->toDateString(), 'reference' => ($fresh->emd_mode === 'bg' ? 'BG/HDFC/' : 'NEFT/BOB/').(810000 + $fresh->id), 'valid_until' => now()->copy()->addMonths(8)->toDateString(),
                ], $billing);
            }

            if (bccomp((string) $fresh->tender_fee, '0', 2) > 0 && $target !== 'preparing') {
                $service->recordEmd($tender->fresh(), 'fee', ['on' => now()->toDateString()], $billing);
            }
        });

        if ($target === 'preparing') {
            return;   // still collecting papers; the EMD is to be paid
        }

        $this->at($found->addDays(3)->setTime(11, 0), function () use ($tender, $planning, $md) {
            app(ApprovalService::class)->submit($tender->fresh(), $planning);
            app(ApprovalService::class)->approve($tender->fresh(), $md, 'Margins and cash flow checked; go ahead');
        });
        $this->at($due->subDay()->setTime(17, 30), fn () => $service->move($tender->fresh(), TenderStage::Submitted, ['submitted_at' => now()->format('Y-m-d\TH:i')], $planning));

        if ($target === 'submitted') {
            return;
        }

        $this->at($due->addDays(3), fn () => $service->move($tender->fresh(), TenderStage::Technical, ['note' => $private ? 'Technical presentation to the client’s engineering team' : 'Technical bids opened; all papers found in order'], $planning));

        if ($target === 'technical') {
            return;
        }

        $win = $target === 'won';
        $bid = (string) $tender->fresh()->bid_total;

        if (! $private) {
            $this->at($due->addDays(8), function () use ($service, $tender, $planning, $n, $bid) {
                foreach ([0, 1, 2] as $k) {
                    $service->addBidder($tender->fresh(), [
                        'name' => self::COMPETITORS[($n + $k) % count(self::COMPETITORS)], 'quoted_value' => bcdiv(bcmul($bid, (string) (97 + $k * 3 + $n % 3), 2), '100', 2), 'qualified' => $k !== 2,
                    ], $planning);
                }
            });
        }

        $l1 = $win ? [] : ['l1_bidder' => self::COMPETITORS[$n % count(self::COMPETITORS)], 'l1_value' => bcdiv(bcmul($bid, '97', 2), '100', 2)];
        $this->at($due->addDays(12), fn () => $service->move($tender->fresh(), TenderStage::Financial, ['our_rank' => $win ? '1' : '2', 'note' => $private ? 'Negotiation meeting: rates finalised' : 'Price bids opened on the portal'] + $l1, $planning));

        if ($target === 'lost') {
            $this->at($due->addDays(20), fn () => $service->move($tender->fresh(), TenderStage::Lost, ['note' => 'L2: the L1 quoted about 3 % lower'], $planning));
            $this->refund($tender, $due->addDays(45));

            return;
        }

        [$workOrder, $months, $pbg] = $award ?? throw new \RuntimeException('A won tender needs its work order.');
        $this->at($due->addDays(22), fn () => $service->move($tender->fresh(), TenderStage::Won, [
            'award_reference' => $workOrder, 'award_date' => now()->toDateString(), 'award_value' => $bid, 'deliver_by' => now()->copy()->addMonths($months)->toDateString(),
            'pbg_amount' => $pbg === null ? '' : bcdiv(bcmul($bid, (string) $pbg, 2), '100', 0), 'pbg_valid_until' => $pbg === null ? '' : now()->copy()->addMonths($months + 12)->toDateString(),
            'note' => 'Work order received; mobilisation within 15 days',
        ], $planning));
        $this->refund($tender, $due->addDays(60));
    }

    private function refund(Tender $tender, CarbonImmutable $on): void
    {
        if ($on->greaterThan($this->today) || $tender->fresh()->emd_state !== 'paid') {
            return;
        }

        $this->at($on->setTime(12, 0), fn () => app(TenderService::class)->recordEmd($tender->fresh(), 'refunded', ['on' => now()->toDateString(), 'note' => 'Released against the performance guarantee / after the result'], $this->people['billing']));
    }

    // ---- losses and budgets ------------------------------------------------------------------------------------------------------

    private function losses(): void
    {
        $template = IndustryTemplate::query()->where('code', 'construction')->firstOrFail();
        $category = fn (string $code) => (string) LossCategory::query()->where('industry_template_id', $template->id)->where('code', $code)->value('id');
        $incidents = app(LossIncidentService::class);
        $workflow = app(LossWorkflowService::class);
        $calc = app(LossCalculationService::class);
        $store = $this->people['store'];
        $qa = $this->people['qa'];
        $planning = $this->people['planning'];
        $as = function (User $who, \Closure $step) {
            Auth::setUser($who);

            return $step();
        };

        $as($this->people['admin'], fn () => app(IndustryTemplateService::class)->enable($template, $this->people['admin']));

        // 1. the 50 bags of PPC scrapped at the central store, reported from the stock ledger and validated by QA
        $scrap = StockMovement::query()->where('movement_type', StockMovement::SCRAP)->firstOrFail();
        $found = app(LossSources::class)->describe('stock_movement', $scrap->id);
        $one = $this->at($this->today->subDays(34)->setTime(14, 0), fn () => $as($store, fn () => $incidents->create([
            'industry_template_id' => (string) $template->id, 'loss_category_id' => $category('material_waste'), 'location_id' => (string) $this->sites['AHD']->id,
            'cost_center_id' => (string) $this->centres['HO-STR']->id, 'occurred_at' => $this->today->subDays(34)->setTime(9, 30)->format('Y-m-d H:i'), 'severity' => 'medium',
            'title' => '50 bags of PPC cement set hard in the central store', 'description' => 'Monsoon seepage through the bay 2 roof; the bottom layers of the stack set hard and were scrapped.',
            'item_id' => (string) $scrap->item_id, 'quantity' => '50', 'source_type' => 'stock_movement', 'source_id' => (string) $scrap->id, 'impact' => $found['impact'] ?? null,
            'custom_fields' => ['project' => 'Central store (common to all sites)', 'work_package' => 'Stores', 'contractor' => '', 'delay_days' => ''],
        ], $store)));
        $this->at($this->today->subDays(33)->setTime(11, 0), function () use ($as, $store, $qa, $workflow, $calc, $one) {
            $as($store, fn () => $workflow->transition($one->fresh(), 'submitted', null, $store));
            $as($qa, fn () => $calc->validateLine($one->impactLines()->firstOrFail(), $qa));
            $as($qa, fn () => $workflow->transition($one->fresh(), 'triage', null, $qa));
        });

        // 2. honeycombing found when the plinth beams of pour 2 were stripped: chipping and micro-concrete, figure validated by QA
        $two = $this->at($this->today->subDays(13)->setTime(17, 0), fn () => $as($planning, fn () => $incidents->create([
            'industry_template_id' => (string) $template->id, 'loss_category_id' => $category('rework'), 'location_id' => (string) $this->sites['SND']->id,
            'cost_center_id' => (string) $this->centres['PRJ-SND']->id, 'occurred_at' => $this->today->subDays(13)->setTime(10, 0)->format('Y-m-d H:i'), 'severity' => 'high',
            'title' => 'Honeycombing in plinth beams PB9–PB11 – chipping and micro-concrete', 'description' => 'Found when the side forms were stripped: poor vibration at congested beam–column joints.',
            'process' => 'Concreting', 'impact' => ['impact_type' => 'actual', 'formula_key' => 'rework', 'inputs' => ['hours' => '64', 'labour_rate' => '420', 'extra_material' => '28500']],
            'custom_fields' => ['project' => 'Pharma warehouse, Sanand', 'work_package' => 'Warehouse plinth beams (pour 2)', 'contractor' => 'Ramesh Patel Civil Labour Contractor', 'delay_days' => '3'],
        ], $planning)));
        $this->at($this->today->subDays(12)->setTime(10, 0), function () use ($as, $planning, $qa, $workflow, $calc, $two) {
            $as($planning, fn () => $workflow->transition($two->fresh(), 'submitted', null, $planning));
            $as($qa, fn () => $calc->validateLine($two->impactLines()->firstOrFail(), $qa));
            $as($qa, fn () => $workflow->transition($two->fresh(), 'triage', null, $qa));
        });

        // 3. a ready-mix truck failed to come: crew and pump idle for a day
        $three = $this->at($this->today->subDays(15)->setTime(19, 0), fn () => $as($planning, fn () => $incidents->create([
            'industry_template_id' => (string) $template->id, 'loss_category_id' => $category('delay'), 'location_id' => (string) $this->sites['SND']->id,
            'cost_center_id' => (string) $this->centres['PRJ-SND']->id, 'occurred_at' => $this->today->subDays(16)->setTime(8, 0)->format('Y-m-d H:i'), 'severity' => 'medium',
            'title' => 'RMC supply delayed by a day – pour 2 rescheduled', 'description' => 'The plant’s batching computer failed; the shuttering crew, pump and vibrators stood idle.',
            'impact' => ['impact_type' => 'actual', 'formula_key' => 'manual', 'inputs' => ['amount' => '62000'], 'assumptions' => '22 workers × ₹850 + pump hire ₹18,000 + supervision ₹25,300 for one day'],
            'custom_fields' => ['project' => 'Pharma warehouse, Sanand', 'work_package' => 'Warehouse plinth beams (pour 2)', 'contractor' => 'Unnati RMC Pvt Ltd (supplier)', 'delay_days' => '1'],
        ], $planning)));
        $this->at($this->today->subDays(15)->setTime(19, 30), fn () => $as($planning, fn () => $workflow->transition($three->fresh(), 'submitted', null, $planning)));

        // 4. a sub-contractor's claim above the measured quantity: an exposure, still a draft
        $this->at($this->today->subDays(3)->setTime(12, 0), fn () => $as($planning, fn () => $incidents->create([
            'industry_template_id' => (string) $template->id, 'loss_category_id' => $category('contractor_overrun'), 'location_id' => (string) $this->sites['SHL']->id,
            'cost_center_id' => (string) $this->centres['PRJ-SHL']->id, 'occurred_at' => $this->today->subDays(3)->setTime(11, 0)->format('Y-m-d H:i'), 'severity' => 'medium',
            'title' => 'Masonry sub-contractor claims 14 % more than the measured quantity – Tower B', 'description' => 'Claim for 145 m³ against 127 m³ measured jointly; deductions for openings disputed.',
            'impact' => ['impact_type' => 'exposure', 'formula_key' => 'manual', 'inputs' => ['amount' => '145000'], 'assumptions' => '18 m³ × ₹8,050 labour rate per m³ if the claim were paid in full'],
            'custom_fields' => ['project' => 'Aakruti Heights, Shela', 'work_package' => 'Tower B AAC block walls, floors 2–4', 'contractor' => 'Ramesh Patel Civil Labour Contractor', 'delay_days' => ''],
        ], $planning)));

        Auth::forgetUser();
    }

    private function budgets(): void
    {
        $billing = $this->people['billing'];
        $md = $this->people['md'];
        $template = IndustryTemplate::query()->where('code', 'construction')->firstOrFail();
        $category = fn (string $code) => LossCategory::query()->where('industry_template_id', $template->id)->where('code', $code)->value('id');
        $seen = [];

        // [cost centre, loss category ('' = all), month (days ago within it), amount]
        foreach ([
            ['HO-STR', 'material_waste', 34, '12000'], ['PRJ-SND', 'rework', 13, '40000'], ['PRJ-SND', '', 13, '90000'], ['PRJ-SHL', '', 3, '75000'],
            ['PRJ-SHL', 'material_waste', 0, '50000'], ['PRJ-VDR', '', 0, '60000'], ['PRJ-SND', '', 0, '80000'], ['PRJ-RJT', '', 0, '40000'], ['PRJ-NSK', '', 0, '30000'],
        ] as [$centre, $code, $daysAgo, $amount]) {
            $month = $this->today->subDays($daysAgo)->format('Y-m');

            if (isset($seen["{$centre}|{$code}|{$month}"])) {
                continue;   // seeded early in a month, "13 days ago" and "today" are the same month: one budget a month
            }

            $seen["{$centre}|{$code}|{$month}"] = true;

            Auth::setUser($billing);
            $budget = app(BudgetService::class)->save(['cost_center_id' => (string) $this->centres[$centre]->id, 'loss_category_id' => $code === '' ? '' : (string) $category($code), 'month' => $month, 'amount' => $amount], $billing);
            app(ApprovalService::class)->submit($budget, $billing);
            Auth::setUser($md);
            app(ApprovalService::class)->approve($budget->fresh(), $md, 'Within the project’s cost plan');
        }

        Auth::forgetUser();
    }

    // ---- the books ---------------------------------------------------------------------------------------------------------------

    private function books(Company $company): void
    {
        $billing = $this->people['billing'];
        $md = $this->people['md'];
        $vouchers = app(VoucherService::class);
        $approvals = app(ApprovalService::class);
        $id = fn (string $key) => (string) $this->ledgers[$key]->id;
        $cc = fn (string $code) => (string) $this->centres[$code]->id;

        Auth::setUser($billing);
        $years = app(FinancialYears::class);
        $start = $years->firstChoices($company->id)[0]['starts_on'];

        if ($years->first($company->id) === null) {
            $years->open($company->id, $billing, $start);
        }

        $post = function (Voucher $voucher) use ($approvals, $billing, $md): Voucher {
            $approvals->submit($voucher, $billing);
            Auth::setUser($md);
            $approvals->approve($voucher->fresh(), $md, 'Checked against the bank statement and the bill');
            Auth::setUser($billing);

            return $voucher->fresh();
        };

        // [days ago, what to do with the voucher: post | submit | draft, input]
        $entry = function (int $daysAgo, string $mode, array $input) use ($vouchers, $approvals, $billing, $post, $start): Voucher {
            $site = (string) ($input['site'] ?? 'AHD');
            unset($input['site']);

            return $this->at($this->moment($daysAgo, '16:00'), function () use ($vouchers, $approvals, $billing, $post, $mode, $input, $start, $site) {
                Auth::setUser($billing);
                $voucher = $vouchers->create($input + ['voucher_date' => max($start, now()->toDateString()), 'location_id' => (string) $this->sites[$site]->id], $billing);

                return match ($mode) {
                    'post' => $post($voucher),
                    'submit' => tap($voucher, fn () => $approvals->submit($voucher, $billing)),
                    default => $voucher,
                };
            });
        };

        // opening balances where the books begin: two projects were already running (bills outstanding, retention held), the rest is the balance sheet
        $opening = [
            ['hdfc', '8540000', ''], ['bob', '2260000', ''], ['cash', '120000', ''], ['petty_shl', '45000', ''], ['aakruti', '11280000', ''], ['medivista', '3840000', ''],
            ['retention', '5420000', ''], ['tds', '1185000', ''], ['emd', '1850000', ''],
            ['cement', '', '1460000'], ['steel', '', '2680000'], ['quarry', '', '640000'], ['adv_medivista', '', '1200000'], ['loan', '', '7500000'], ['capital', '', '10000000'],
        ];
        $debits = array_sum(array_map(fn (array $l) => (int) ($l[1] ?: 0), $opening));
        $credits = array_sum(array_map(fn (array $l) => (int) ($l[2] ?: 0), $opening));
        $opening[] = ['reserve', '', (string) ($debits - $credits)];
        // the parties' balances are opening bills (A2): the clients' RA bills not yet paid, the suppliers' bills not yet paid
        $openingBills = [
            'aakruti' => ['RA Bills 06 & 07 – Aakruti Heights', 50], 'medivista' => ['RA Bill No. 03 – Medivista warehouse', 30],
            'cement' => ['SAC/25-26/1842', 40], 'steel' => ['GIT/2526/0977', 35], 'quarry' => ['NSA/25-26/2954', 25],
        ];
        $this->at(CarbonImmutable::parse($start)->setTime(10, 0), fn () => $post($vouchers->create([
            'voucher_type' => 'opening', 'location_id' => (string) $this->sites['AHD']->id, 'narration' => 'Balances brought forward from the previous books (audited balance sheet)',
            'lines' => array_map(fn (array $l) => array_filter(['ledger_id' => $id($l[0]), 'debit' => $l[1], 'credit' => $l[2]], fn ($v) => $v !== '') + (isset($openingBills[$l[0]]) ? [
                'bill_mode' => 'new', 'bill_reference' => $openingBills[$l[0]][0],
                'bill_date' => CarbonImmutable::parse($start)->subDays($openingBills[$l[0]][1])->toDateString(),
            ] : []), $opening),
        ], $billing)));

        // RA bills (running account bills) to the clients: the gross work value to revenue, charged to the project; GST 18 % as CGST + SGST
        $raBill = function (int $daysAgo, string $mode, string $client, string $centre, string $site, string $number, string $gross, string $workOrder) use ($entry, $id, $cc) {
            $half = bcdiv(bcmul($gross, '9', 2), '100', 2);

            return $entry($daysAgo, $mode, ['voucher_type' => 'journal', 'site' => $site, 'reference_no' => $number, 'narration' => "{$number} against work order {$workOrder} – work done as per the joint measurement",
                'lines' => [
                    ['ledger_id' => $id($client), 'debit' => bcadd($gross, bcmul($half, '2', 2), 2), 'bill_mode' => 'new', 'bill_reference' => $number],
                    ['ledger_id' => $id('revenue'), 'credit' => $gross, 'cost_center_id' => $cc($centre)],
                    ['ledger_id' => $id('out_cgst'), 'credit' => $half], ['ledger_id' => $id('out_sgst'), 'credit' => $half],
                ]]);
        };

        // the client's deductions (TDS 194C, GST TDS, retention) and the money received
        $received = function (int $daysAgo, string $mode, string $client, string $site, string $what, array $deductions, string $amount, string $utr) use ($entry, $id) {
            if ($deductions !== []) {
                $lines = array_map(fn (string $key, string $value) => ['ledger_id' => $id($key), 'debit' => $value], array_keys($deductions), array_values($deductions));
                $lines[] = ['ledger_id' => $id($client), 'credit' => (string) array_sum(array_map('intval', $deductions)), 'bill_mode' => 'oldest'];
                $entry($daysAgo, $mode, ['voucher_type' => 'journal', 'site' => $site, 'reference_no' => $what, 'narration' => "Deductions by the client from {$what}", 'lines' => $lines]);
            }

            $entry($daysAgo, $mode, ['voucher_type' => 'receipt', 'site' => $site, 'head_ledger_id' => $id('hdfc'), 'reference_no' => $utr, 'narration' => "Received against {$what}",
                'lines' => [['ledger_id' => $id($client), 'amount' => $amount]]]);
        };

        // a supplier's bill for a goods receipt, valued exactly as received (before GST) and charged to the project of the receiving branch
        $bill = function (string $receipt, int $daysAgo, string $centre) use ($entry, $id, $cc) {
            $grn = $this->receipts[$receipt]->fresh() ?? throw new \RuntimeException("No receipt {$receipt}.");
            $taxable = '0';
            $tax = '0';

            foreach ($grn->items()->get() as $line) {
                $value = bcadd(bcmul((string) $line->base_accepted, (string) $line->unit_cost, 4), '0.005', 2);
                $taxable = bcadd($taxable, $value, 2);
                $tax = bcadd($tax, bcadd(bcdiv(bcmul($value, (string) Item::query()->whereKey($line->item_id)->value('gst_rate'), 4), '100', 4), '0.005', 2), 2);
            }

            $half = bcdiv($tax, '2', 2);
            $po = PurchaseOrder::query()->whereKey($grn->purchase_order_id)->value('po_number');

            return $entry($daysAgo, 'post', ['voucher_type' => 'journal', 'site' => array_search((int) $grn->location_id, array_map(fn (Location $l) => (int) $l->id, $this->sites), true) ?: 'AHD',
                'reference_no' => (string) $grn->supplier_invoice_no, 'narration' => "Purchase bill {$grn->supplier_invoice_no} against {$po} / {$grn->grn_number}",
                'lines' => [
                    ['ledger_id' => $id('purchase'), 'debit' => $taxable, 'cost_center_id' => $cc($centre)],
                    ['ledger_id' => $id('in_cgst'), 'debit' => $half], ['ledger_id' => $id('in_sgst'), 'debit' => bcsub($tax, $half, 2)],
                    ['ledger_id' => (string) $grn->supplier_ledger_id, 'credit' => bcadd($taxable, $tax, 2), 'bill_mode' => 'new', 'bill_reference' => (string) $grn->supplier_invoice_no],
                ]]);
        };

        $pay = fn (int $daysAgo, string $mode, string $head, array $lines, string $reference, string $narration, string $site = 'AHD') => $entry($daysAgo, $mode, [
            'voucher_type' => 'payment', 'site' => $site, 'head_ledger_id' => $id($head), 'reference_no' => $reference, 'narration' => $narration,
            'lines' => array_map(fn (array $l) => array_filter(['ledger_id' => $id($l[0]), 'amount' => $l[1], 'cost_center_id' => isset($l[2]) ? $cc($l[2]) : ''], fn ($v) => $v !== ''), $lines),
        ]);

        $raBill(66, 'post', 'aakruti', 'PRJ-SHL', 'SHL', 'RA Bill No. 08 – Aakruti Heights', '4200000', 'ALL/AH/WO/2025/017');
        $received(60, 'post', 'aakruti', 'SHL', 'RA Bills 06 & 07 – Aakruti Heights', ['retention' => '478000', 'tds' => '191000'], '10611000', 'UTR HDFCR52026092811');
        $bill('PA#58', 56, 'HO-STR');
        $pay(48, 'post', 'hdfc', [['cement', '1460000']], 'NEFT N2026101402', 'Shree Ambika Cement – balance brought forward');
        $bill('PB#50', 48, 'HO-STR');
        $pay(45, 'post', 'hdfc', [['steel', '2680000']], 'RTGS R2026101788', 'Gujarat Ispat – balance brought forward');
        $entry(42, 'post', ['voucher_type' => 'journal', 'site' => 'SHL', 'reference_no' => 'RPC/RA-05', 'narration' => 'Labour bill RA-05 – Tower A floors 5 and 6 (shuttering, steel fixing, concreting); TDS 1 %',
            'lines' => [['ledger_id' => $id('subcontract'), 'debit' => '840000', 'cost_center_id' => $cc('PRJ-SHL')], ['ledger_id' => $id('sub1'), 'credit' => '831600', 'bill_mode' => 'new', 'bill_reference' => 'RPC/RA-05'], ['ledger_id' => $id('tds_payable'), 'credit' => '8400']]]);
        $bill('SQ1#42', 40, 'PRJ-SHL');
        $entry(40, 'post', ['voucher_type' => 'contra', 'head_ledger_id' => $id('hdfc'), 'reference_no' => 'CHQ 004512', 'narration' => 'Cash for the Shela site petty cash', 'lines' => [['ledger_id' => $id('petty_shl'), 'amount' => '150000']]]);
        $pay(38, 'post', 'petty_shl', [['diesel', '48500', 'PRJ-SHL'], ['wages', '62000', 'PRJ-SHL']], 'PCV/SHL/118', 'Diesel for the batching plant and DG; daily-rated helpers for the week', 'SHL');
        $raBill(36, 'post', 'medivista', 'PRJ-SND', 'SND', 'RA Bill No. 04 – Medivista warehouse', '3600000', 'MPPL/WO/25-26/0387');
        $received(35, 'post', 'medivista', 'SND', 'RA Bill No. 03 – Medivista warehouse (brought forward)', [], '3840000', 'UTR ICICR52026102244');
        $raBill(34, 'post', 'pwd', 'PRJ-VDR', 'VDR', 'RA Bill No. 01 – District hospital block', '6800000', 'EE/PWD(B)/VDR/WO/118/2026-27');
        $bill('RJ1#34', 32, 'PRJ-RJT');
        $bill('V1#33', 31, 'PRJ-VDR');
        $pay(30, 'post', 'hdfc', [['quarry', '640000']], 'NEFT N2026103011', 'Narmada Sand & Aggregates – balance brought forward');
        $bill('D1#27', 26, 'PRJ-SND');
        $bill('V2#28', 26, 'PRJ-VDR');
        $received(28, 'post', 'aakruti', 'SHL', 'RA Bill No. 08 – Aakruti Heights', ['retention' => '210000', 'tds' => '84000'], '4662000', 'UTR HDFCR52026110431');
        $raBill(26, 'post', 'water', 'PRJ-RJT', 'RJT', 'RA Bill No. 01 – ESR and rising main', '4200000', 'WSD/RJT/WO/2026-27/052');
        $pay(25, 'post', 'hdfc', [['sub1', '831600']], 'NEFT N2026110702', 'Ramesh Patel – labour bill RA-05 (net of TDS)', 'SHL');
        $raBill(22, 'post', 'aakruti', 'PRJ-SHL', 'SHL', 'RA Bill No. 09 – Aakruti Heights', '4650000', 'ALL/AH/WO/2025/017');
        $entry(21, 'post', ['voucher_type' => 'contra', 'head_ledger_id' => $id('hdfc'), 'reference_no' => 'CHQ 004538', 'narration' => 'Cash for the Vadodara site petty cash', 'lines' => [['ledger_id' => $id('petty_vdr'), 'amount' => '100000']]]);
        $pay(20, 'post', 'petty_vdr', [['diesel', '38200', 'PRJ-VDR'], ['testing', '9800', 'PRJ-VDR']], 'PCV/VDR/041', 'DG set diesel; brick and cube tests at the NABL lab', 'VDR');

        // a lab bill booked to general site expenses by mistake: reversed (approved like any voucher) and booked again to testing charges
        $wrong = $pay(19, 'post', 'petty_shl', [['site_exp', '12400', 'PRJ-SHL']], 'PCV/SHL/131', 'Cube and steel tests – NABL lab', 'SHL');
        $this->at($this->moment(18, '11:00'), fn () => $post($vouchers->reverse($wrong, now()->toDateString(), 'Booked to site expenses instead of testing charges', $billing)));
        $pay(18, 'post', 'petty_shl', [['testing', '12400', 'PRJ-SHL']], 'PCV/SHL/131', 'Cube and steel tests – NABL lab', 'SHL');
        $received(18, 'post', 'pwd', 'VDR', 'RA Bill No. 01 – District hospital block', ['tds' => '136000', 'gst_tds' => '136000', 'retention' => '340000'], '7412000', 'UTR SBINR52026111409');
        $bill('S#20', 17, 'PRJ-SHL');
        $pay(16, 'post', 'hdfc', [['steel', '1000000']], 'RTGS R2026111602', 'Gujarat Ispat – part payment against bill GIT/2627/1143');
        $entry(15, 'post', ['voucher_type' => 'receipt', 'site' => 'NSK', 'head_ledger_id' => $id('hdfc'), 'reference_no' => 'UTR KKBKR52026111701', 'narration' => 'Mobilisation advance (10 % of the contract value) against bank guarantee',
            'lines' => [['ledger_id' => $id('adv_godavari'), 'amount' => '12890000']]]);
        $raBill(14, 'post', 'medivista', 'PRJ-SND', 'SND', 'RA Bill No. 05 – Medivista warehouse', '4100000', 'MPPL/WO/25-26/0387');
        $bill('N#13', 11, 'PRJ-NSK');
        $entry(12, 'post', ['voucher_type' => 'journal', 'site' => 'SHL', 'reference_no' => 'SSPE/07', 'narration' => 'Plumbing and electrical labour – Tower A sleeves and conduiting, floors 1–4; TDS 2 %',
            'lines' => [['ledger_id' => $id('subcontract'), 'debit' => '360000', 'cost_center_id' => $cc('PRJ-SHL')], ['ledger_id' => $id('sub2'), 'credit' => '352800', 'bill_mode' => 'new', 'bill_reference' => 'SSPE/07'], ['ledger_id' => $id('tds_payable'), 'credit' => '7200']]]);
        $pay(10, 'post', 'hdfc', [['cement', '500000'], ['cement2', '379960']], 'NEFT N2026112210', 'Cement suppliers – part payment (Shree Ambika) and bill SCB/26-27/0219 (Sardar)');
        $pay(9, 'post', 'hdfc', [['hire_charges', '142000', 'PRJ-RJT']], 'NEFT N2026112311', 'Excavator and crane hire for the rising main trench – Mahadev Earthmovers', 'RJT');
        $raBill(8, 'post', 'pwd', 'PRJ-VDR', 'VDR', 'RA Bill No. 02 – District hospital block', '5800000', 'EE/PWD(B)/VDR/WO/118/2026-27');
        $pay(6, 'post', 'hdfc', [['salaries', '620000', 'HO-OVH'], ['salaries', '480000', 'PRJ-SHL'], ['salaries', '310000', 'PRJ-VDR'], ['salaries', '210000', 'PRJ-SND'], ['salaries', '140000', 'PRJ-RJT'], ['salaries', '100000', 'PRJ-NSK']],
            'SAL/2026-11', 'Staff salaries for November: head office and site staff charged to their projects');
        $pay(5, 'post', 'hdfc', [['rent', '125000', 'HO-OVH']], 'NEFT N2026112801', 'Head office rent for the month');
        $received(4, 'post', 'medivista', 'SND', 'RA Bill No. 04 – Medivista warehouse', ['retention' => '180000', 'tds' => '72000'], '3996000', 'UTR ICICR52026112903');

        // waiting for the MD, and a draft
        $raBill(3, 'submit', 'aakruti', 'PRJ-SHL', 'SHL', 'RA Bill No. 10 – Aakruti Heights', '4480000', 'ALL/AH/WO/2025/017');
        $pay(2, 'submit', 'hdfc', [['quarry', '176767.50']], 'NEFT N2026113001', 'Narmada Sand & Aggregates – bill NSA/26-27/3321 (Shela)', 'SHL');
        $received(1, 'submit', 'water', 'RJT', 'RA Bill No. 01 – ESR and rising main', ['tds' => '84000', 'gst_tds' => '84000', 'retention' => '210000'], '4578000', 'UTR SBINR52026120101');
        $pay(0, 'draft', 'hdfc', [['pipes', '1000000']], 'RTGS (to be issued)', 'Jalpath Pipes – part payment against bill JPF/26-27/0577', 'RJT');

        Auth::forgetGuards();
    }

    // ---- enquiries and tasks -------------------------------------------------------------------------------------------------------

    private function enquiries(): void
    {
        $leads = app(LeadService::class);
        $followups = app(FollowupService::class);
        $planning = $this->people['planning'];
        $source = fn (string $code) => (string) LeadSource::query()->where('code', $code)->value('id');
        $outcome = fn (string $code) => (string) FollowupOutcome::query()->where('code', $code)->value('id');

        // [name, contact, source, requirement, expected value, days ago, story: new | contacted | qualified | lost | planned]
        foreach ([
            ['Shubh Lifespaces LLP – Shubh Residency (G + 12), Gota', 'Jignesh Shah', 'REFERENCE', 'Two residential towers of about 1.8 lakh sq ft; wants civil and finishing rates per sq ft and a 30-month programme', '280000000', 18, 'qualified'],
            ['Krishna Polymers – factory civil works and G + 1 office, Changodar', 'Viral Patel', 'WEBSITE', 'Foundations and flooring for a 40,000 sq ft PEB shed (shed by others) and an RCC office', '34000000', 9, 'contacted'],
            ['Sunrise Education Trust – school building, Bopal', 'Dr. Meera Iyer', 'FIELD', 'G + 3 school block with 24 classrooms, labs and a library', '65000000', 3, 'new'],
            ['Aarav Multispeciality Hospital – OPD wing extension, Naroda', 'Dr. Ketan Desai', 'REFERENCE', 'Two floors over the existing OPD block; works while the hospital runs', '22000000', 5, 'planned'],
            ['Bavla Logistics Park – warehouse civil works', 'Sanjay Mehta', 'INDIAMART', 'Civil works for 1.2 lakh sq ft of warehouses with trimix floors', '98000000', 26, 'lost'],
            ['Vihaan Bungalows – 24 villas, Thaltej', 'Rohit Agarwal', 'TELECALLER', 'Turnkey construction of 24 villas of about 4,000 sq ft each', '140000000', 12, 'contacted'],
        ] as $n => [$name, $person, $code, $requirement, $value, $daysAgo, $story]) {
            $lead = $this->at($this->today->subDays($daysAgo)->setTime(11, 0), fn () => $leads->create([
                'lead' => [
                    'location_id' => (string) $this->sites['AHD']->id, 'lead_source_id' => $source($code), 'name' => $name, 'mobile' => '9'.sprintf('%09d', 813000000 + $n * 7919),
                    'contact_person' => $person, 'email' => 'contact'.($n + 1).'@enquiry.test', 'city' => 'Ahmedabad', 'pin_code' => '380054', 'requirement' => $requirement, 'expected_value' => $value,
                ],
                'interests' => [],
            ], $planning));

            $contactAt = $this->today->subDays($daysAgo - 1)->setTime(12, 0);

            if (in_array($story, ['contacted', 'qualified'], true)) {
                $this->at($contactAt, fn () => $followups->log($lead->fresh(), ['log' => [
                    'type' => 'visit', 'outcome_id' => $outcome($story === 'qualified' ? 'INTERESTED' : 'MEETING_FIXED'), 'notes' => 'Met the client; drawings shared; site visit and BOQ to follow',
                    'next_at' => $this->today->addDays(2 + $n)->setTime(11, 0)->format('Y-m-d\TH:i'), 'next_type' => 'visit',
                ]], $planning));
            }

            if ($story === 'qualified') {
                $this->at($contactAt->addMinutes(15), fn () => $leads->changeStage($lead->fresh(), LeadStage::Qualified, $planning, 'Drawings received; budget approved by their board'));
            } elseif ($story === 'lost') {
                $this->at($contactAt, fn () => $leads->changeStage($lead->fresh(), LeadStage::Lost, $planning, 'Awarded to a contractor about 6 % cheaper', (int) LostReason::query()->where('code', 'PRICE')->value('id')));
            } elseif ($story === 'planned') {
                $this->at($contactAt, fn () => $followups->schedule($lead->fresh(), ['plan' => [
                    'scheduled_at' => $this->today->addDay()->setTime(16, 0)->format('Y-m-d\TH:i'), 'type' => 'call', 'assigned_to' => '', 'notes' => 'Call to fix a site visit with the hospital’s engineer',
                ]], $planning));
            }
        }
    }

    private function tasks(): void
    {
        $tasks = app(TaskService::class);

        // [who, title, description, priority, due in days]
        foreach ([
            ['billing', 'Submit RA Bill No. 11 – Aakruti Heights with the measurement sheets', 'Joint measurement of Tower A floor 7 and Tower B masonry done on Friday; attach the abstract and the cube reports', 'high', 3],
            ['billing', 'Follow up PWD Vadodara for RA Bill No. 02', 'Bill submitted to the EE’s office; check that it has gone to the divisional accountant', 'normal', 1],
            ['billing', 'Reconcile the Shree Ambika Cement ledger for November', 'Match their statement with our receipts and the rejected bags', 'normal', 5],
            ['planning', 'Collect the 7-day cube results – Sanand pour 3', 'Cubes cast on the floor slab pour; results due from the NABL lab, then record them on the open inspection', 'high', 1],
            ['planning', 'Material reconciliation – Tower A floors 6 and 7', 'Theoretical consumption from the work package against the issues; explain any cement variance above 2 %', 'normal', 4],
            ['planning', 'Send the BBS for the Tower B 8th floor slab to the bar-bending yard', 'BBS rev. 0 from the structural drawings S-B-08; 12 mm and 16 mm', 'urgent', 1],
        ] as [$who, $title, $description, $priority, $dueIn]) {
            $tasks->create([
                'title' => $title, 'description' => $description, 'priority' => $priority, 'due_at' => $this->today->addDays($dueIn)->setTime(17, 0)->format('Y-m-d\TH:i'),
                'remind_at' => '', 'recurrence' => 'none', 'assigned_to' => '',
            ], $this->people[$who]);
        }
    }

    // ---- the timeline ---------------------------------------------------------------------------------------------------------------

    /** Schedule a step at a moment `$daysAgo` days back (negative = ahead) at `$time`; the timeline is played in time order by play(). */
    private function on(int $daysAgo, string $time, \Closure $step): void
    {
        $this->timeline[] = [$this->moment($daysAgo, $time), count($this->timeline), $step];
    }

    /** `$daysAgo` days back at `$time`, but never later than a few minutes before the seeder runs (today's steps keep their order by the timeline index). */
    private function moment(int $daysAgo, string $time): CarbonImmutable
    {
        $moment = $this->today->subDays($daysAgo)->setTimeFromTimeString($time);

        return $moment->greaterThan($this->now->subMinutes(5)) ? $this->now->subMinutes(5) : $moment;
    }

    private function play(): void
    {
        usort($this->timeline, fn (array $a, array $b) => [$a[0]->getTimestamp(), $a[1]] <=> [$b[0]->getTimestamp(), $b[1]]);

        foreach ($this->timeline as [$moment, , $step]) {
            $this->at($moment, $step);
        }

        $this->timeline = [];
    }

    /**
     * A purchase order made by Procurement, checked by Billing that afternoon and — from ₹5 lakh — signed off by the MD the same evening.
     *
     * @param  list<array{0: string, 1: string, 2: string, 3: string, 4?: string}>  $lines  [item, unit, quantity, rate, "<requisition>:<line index>"]
     */
    private function order(string $key, int $daysAgo, string $site, string $supplier, array $lines, int $leadDays, string $outcome, string $terms = self::PO_TERMS): void
    {
        $this->on($daysAgo, '11:00', function () use ($key, $site, $supplier, $lines, $leadDays, $outcome, $terms) {
            $order = app(PurchaseOrderService::class)->create([
                'location_id' => (string) $this->sites[$site]->id, 'supplier_ledger_id' => (string) $this->ledgers[$supplier]->id, 'po_date' => now()->toDateString(),
                'expected_date' => now()->copy()->addDays($leadDays)->toDateString(), 'terms' => $terms,
                'items' => array_map(fn (array $l) => $this->poLine($l), $lines),
            ], $this->people['procurement']);
            $this->orders[$key] = $order;

            if ($outcome !== 'draft') {
                app(ApprovalService::class)->submit($order, $this->people['procurement']);
            }
        });

        if (in_array($outcome, ['draft', 'pending_l1'], true)) {
            return;
        }

        $this->on($daysAgo, '15:30', fn () => app(ApprovalService::class)->approve($this->orders[$key]->fresh(), $this->people['billing'], 'Rates checked against the quotation and the indent'));

        if ($outcome === 'pending_l2') {
            return;
        }

        $this->on($daysAgo, '18:30', function () use ($key) {
            if ($this->orders[$key]->fresh()->isPendingApproval()) {
                app(ApprovalService::class)->approve($this->orders[$key]->fresh(), $this->people['md'], 'Approved');
            }
        });
    }

    /**
     * @param  array{0: string, 1: string, 2: string, 3: string, 4?: string}  $line
     * @return array<string, string>
     */
    private function poLine(array $line): array
    {
        $row = ['item_id' => (string) $this->item($line[0])->id, 'unit_id' => $this->unit($line[1]), 'quantity' => $line[2], 'rate' => $line[3]];

        if (isset($line[4])) {
            [$requisition, $index] = explode(':', $line[4]);
            $row['requisition_item_id'] = (string) $this->requisitions[$requisition]->items()->orderBy('id')->get()[(int) $index]->id;
        }

        return $row;
    }

    /**
     * Award a request for quotation and send the resulting order for approval.
     *
     * @param  \Closure(Rfq): array<int|string, string>  $choices
     * @param  (\Closure(Rfq): array<int|string, string>)|array<int|string, string>  $reasons
     */
    private function awarded(string $rfqKey, string $orderKey, int $daysAgo, \Closure $choices, \Closure|array $reasons): void
    {
        $this->on($daysAgo, '11:00', function () use ($rfqKey, $orderKey, $choices, $reasons) {
            $rfq = $this->rfqs[$rfqKey]->fresh() ?? throw new \RuntimeException("No RFQ {$rfqKey}.");
            $orders = app(RfqService::class)->award($rfq, $choices($rfq), $reasons instanceof \Closure ? $reasons($rfq) : $reasons, $this->people['procurement']);
            $this->orders[$orderKey] = $orders[0];
            app(ApprovalService::class)->submit($orders[0], $this->people['procurement']);
        });
        $this->on($daysAgo, '15:30', fn () => app(ApprovalService::class)->approve($this->orders[$orderKey]->fresh(), $this->people['billing'], 'Lowest valid quotation (or reason recorded) – rates match the comparison'));
        $this->on($daysAgo - 1 >= 0 ? $daysAgo - 1 : 0, '10:00', function () use ($orderKey) {
            if ($this->orders[$orderKey]->fresh()->isPendingApproval()) {
                app(ApprovalService::class)->approve($this->orders[$orderKey]->fresh(), $this->people['md'], 'Approved');
            }
        });
    }

    /**
     * A goods receipt made by the site store, checked by Billing against the order and the supplier's invoice (the stock is posted when it is approved).
     *
     * @param  array<int, array<string, string|int>>  $lines  order line index => accepted, rejected, reason, batch, mfg (days before the receipt)
     */
    private function receive(string $orderKey, int $daysAgo, string $time, string $invoice, array $lines, bool $approve = true): void
    {
        $this->on($daysAgo, $time, function () use ($orderKey, $daysAgo, $invoice, $lines, $approve) {
            $order = $this->orders[$orderKey]->fresh() ?? throw new \RuntimeException("No order {$orderKey}.");
            $orderLines = $order->items()->orderBy('line_no')->get()->values();
            $input = [];

            foreach ($lines as $index => $row) {
                $entry = ['accepted' => (string) $row['accepted'], 'rejected' => (string) ($row['rejected'] ?? '0'), 'reject_reason' => (string) ($row['reason'] ?? '')];

                if (isset($row['batch'])) {
                    $made = CarbonImmutable::parse(now()->toDateString())->subDays((int) $row['mfg']);
                    $entry += ['batch_no' => (string) $row['batch'], 'mfg_date' => $made->toDateString(), 'expiry_date' => $made->addDays(90)->toDateString()];
                }

                $input[$orderLines[$index]->id] = $entry;
            }

            $grn = app(GrnService::class)->create($order, ['grn_date' => now()->toDateString(), 'supplier_invoice_no' => $invoice, 'lines' => $input], $this->people['store']);
            app(ApprovalService::class)->submit($grn, $this->people['store']);
            $this->receipts[$orderKey.'#'.$daysAgo] = $grn;

            if ($approve) {
                app(ApprovalService::class)->approve($grn->fresh(), $this->people['billing'], 'Quantities and rates match the order and the supplier’s invoice');
            }
        });
    }

    /** Send the goods rejected at a receipt back to the supplier on a debit note (approved by Billing). */
    private function purchaseReturn(string $receipt, int $daysAgo, string $reason, string $vehicle, string $quantity): void
    {
        $this->on($daysAgo, '11:00', function () use ($receipt, $reason, $vehicle, $quantity) {
            $grn = $this->receipts[$receipt]->fresh() ?? throw new \RuntimeException("No receipt {$receipt}.");
            $line = $grn->items()->orderBy('line_no')->firstOrFail();
            $return = app(PurchaseReturnService::class)->create($grn, ['reason' => $reason, 'vehicle_no' => $vehicle, 'lines' => ['accepted' => [], 'rejected' => [$line->id => $quantity]]], $this->people['store']);
            app(ApprovalService::class)->submit($return, $this->people['store']);
            app(ApprovalService::class)->approve($return->fresh(), $this->people['billing'], 'Debit note agreed with the supplier');
        });
    }

    /** @param  list<array{0: string, 1: string, 2: string}>  $lines  [item, unit, quantity] */
    private function requisition(string $key, int $daysAgo, string $site, int $neededIn, string $purpose, array $lines, string $outcome, string $priority = 'normal'): void
    {
        $this->on($daysAgo, '10:00', function () use ($key, $site, $neededIn, $purpose, $lines, $outcome, $priority) {
            $requisition = app(PurchaseRequisitionService::class)->create([
                'location_id' => (string) $this->sites[$site]->id, 'needed_by' => now()->copy()->addDays($neededIn)->toDateString(), 'purpose' => $purpose, 'priority' => $priority,
                'department_id' => (string) Department::query()->where('code', 'PLN')->value('id'),
                'items' => array_map(fn (array $l) => ['item_id' => (string) $this->item($l[0])->id, 'unit_id' => $this->unit($l[1]), 'quantity' => $l[2]], $lines),
            ], $this->people['planning']);
            $this->requisitions[$key] = $requisition;

            if ($outcome !== 'draft') {
                app(ApprovalService::class)->submit($requisition, $this->people['planning']);
            }
        });

        if ($outcome === 'approved') {
            $this->on($daysAgo, '10:45', fn () => app(ApprovalService::class)->approve($this->requisitions[$key]->fresh(), $this->people['md'], 'Quantities checked against the BOQ and the work programme'));
        }
    }

    /** @param  array<string, string>  $quantities  item => quantity in base units */
    private function move(int $daysAgo, string $time, string $from, string $to, array $quantities, string $reason): void
    {
        $this->on($daysAgo, $time, function () use ($from, $to, $quantities, $reason) {
            foreach ($quantities as $code => $quantity) {
                foreach ($this->portions($from, $code, $quantity) as [$batch, $part]) {
                    app(StockService::class)->transfer($this->item($code), $this->sites[$from]->id, $this->sites[$to]->id, $part, $batch, $reason, $this->people['store']);
                }
            }
        });
    }

    private function package(string $key, string $site, string $bom, string $planned, int $startDaysAgo, int $endDaysAhead, string $remarks, bool $release = true, ?int $createdDaysAgo = null): void
    {
        $this->packageSite[$key] = $site;

        $this->on($createdDaysAgo ?? $startDaysAgo, '09:00', function () use ($key, $site, $bom, $planned, $startDaysAgo, $endDaysAhead, $remarks, $release) {
            $orders = app(ProductionOrderService::class);
            $order = $orders->create([
                'location_id' => (string) $this->sites[$site]->id, 'bom_id' => (string) $this->boms[$bom]->id, 'planned_quantity' => $planned,
                'planned_start' => $this->today->subDays($startDaysAgo)->toDateString(), 'planned_end' => $this->today->addDays($endDaysAhead)->toDateString(), 'remarks' => $remarks,
            ], $this->people['planning']);
            $this->packages[$key] = $release ? $orders->release($order, $this->people['planning']) : $order;
        });
    }

    /** @param  array<string, string>  $quantities  item => quantity in base units */
    private function issue(int $daysAgo, string $time, string $package, array $quantities): void
    {
        $this->on($daysAgo, $time, function () use ($daysAgo, $package, $quantities) {
            $components = $this->packages[$package]->components()->get()->keyBy('item_id');

            foreach ($quantities as $code => $quantity) {
                foreach ($this->portions($this->packageSite[$package], $code, $quantity) as $n => [$batch, $part]) {
                    app(ProductionOrderService::class)->issue($this->packages[$package]->fresh(), (int) $components[$this->item($code)->id]->id, $batch?->id, $part,
                        "con-{$package}-{$daysAgo}-{$code}-{$n}", $this->people['planning']);
                }
            }
        });
    }

    /**
     * Split a quantity over the usable batches of an item at a branch, oldest first (an item without batches is one portion).
     *
     * @return list<array{0: Batch|null, 1: string}>
     */
    private function portions(string $site, string $code, string $quantity): array
    {
        $item = $this->item($code);

        if ($item->tracking !== 'batch') {
            return [[null, $quantity]];
        }

        $rows = DB::table('stock_balances')->where('company_id', $item->company_id)->where('location_id', $this->sites[$site]->id)->where('item_id', $item->id)
            ->where('batch_key', '>', 0)->where('quantity', '>', 0)->orderBy('batch_key')->get(['batch_key', 'quantity']);
        $left = bcadd($quantity, '0', 3);
        $out = [];

        foreach ($rows as $row) {
            $batch = Batch::query()->find($row->batch_key);

            if ($batch === null || $batch->status !== 'active' || ($batch->expiry_date !== null && $batch->expiry_date->toDateString() < now()->toDateString())) {
                continue;   // expired or held: it can be scrapped, not moved
            }

            $take = bccomp((string) $row->quantity, $left, 3) >= 0 ? $left : bcadd((string) $row->quantity, '0', 3);
            $out[] = [$batch, $take];
            $left = bcsub($left, $take, 3);

            if (bccomp($left, '0', 3) <= 0) {
                return $out;
            }
        }

        throw new \RuntimeException("The demo story asks for more {$code} at {$site} than is there.");
    }

    // ---- helpers --------------------------------------------------------------------------------------------------------------------

    private function item(string $code): Item
    {
        return Item::query()->where('code', $code)->firstOrFail();
    }

    private function unit(string $code): string
    {
        return (string) Unit::query()->where('code', $code)->value('id');
    }

    private function gstin(string $stateCode, string $pan): string
    {
        $first14 = $stateCode.$pan.'1Z';

        return $first14.Gstin::checkCharacter($first14);
    }

    /** @return list<array<string, mixed>> */
    private function address(string $stateCode, string $line, string $city, string $pin): array
    {
        return [[
            'id' => '', 'label' => 'Registered office', 'is_billing' => true, 'is_shipping' => true, 'is_default_billing' => true, 'is_default_shipping' => true,
            'line1' => $line, 'line2' => '', 'city' => $city, 'state_id' => (string) State::query()->where('gst_code', $stateCode)->value('id'), 'district_id' => '',
            'pin_code' => $pin, 'gstin' => '', 'phone' => '',
        ]];
    }

    /**
     * @param  array<string, mixed>  $ledger
     * @param  array<string, mixed>  $extra
     */
    private function ledger(LedgerType $type, User $by, array $ledger, array $extra = []): Ledger
    {
        $input = [
            'ledger' => [
                'code' => '', 'legal_name' => '', 'customer_kind' => '', 'gstin' => '', 'pan' => '', 'email' => '', 'phone' => '', 'credit_days' => '', 'credit_limit' => '',
                'lead_time_days' => '', 'payment_preferences' => [], 'status' => 'active', 'remarks' => '', ...$ledger,
                'account_group_id' => (string) AccountGroup::query()->where('code', $ledger['group'])->value('id'),
            ],
            'addresses' => [], 'contacts' => [], 'bank' => null, ...$extra,
        ];
        unset($input['ledger']['group']);

        return app(LedgerService::class)->save($type, $input, null, $by);
    }

    private function approveLedger(Ledger $ledger, User $submitter, User $decider): void
    {
        app(ApprovalService::class)->submit($ledger, $submitter);
        app(ApprovalService::class)->approve($ledger->fresh(), $decider, 'Verified against the GST certificate and a cancelled cheque');
    }

    private function location(Company $company, string $code, string $name, string $city, string $state, string $stateCode, string $pin, float $lat, float $lng): Location
    {
        $existing = Location::withoutGlobalScopes()->where('company_id', $company->id)->where('code', $code)->first();

        if ($existing) {
            return $existing;
        }

        $location = new Location([
            'code' => $code, 'name' => $name, 'city' => $city, 'state' => $state, 'state_code' => $stateCode, 'pin_code' => $pin, 'latitude' => $lat, 'longitude' => $lng, 'status' => 'active',
        ]);
        // GST is registered per state: the Nashik site has a Maharashtra registration of its own (same PAN, fictitious)
        if ($company->gstin && Gstin::stateCode((string) $company->gstin) !== $stateCode) {
            $first14 = $stateCode.Gstin::pan((string) $company->gstin).'1Z';
            $location->gstin = $first14.Gstin::checkCharacter($first14);
        }

        $location->forceFill(['company_id' => $company->id])->save();

        return $location;
    }

    /**
     * @template T
     *
     * @param  \Closure(): T  $step
     * @return T
     */
    private function at(CarbonInterface $moment, \Closure $step): mixed
    {
        return Carbon::withTestNow($moment, $step);
    }
}

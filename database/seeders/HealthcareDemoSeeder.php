<?php

namespace Database\Seeders;

use App\Models\User;
use App\Modules\CRM\Enums\LeadStage;
use App\Modules\CRM\Models\FollowupOutcome;
use App\Modules\CRM\Models\Lead;
use App\Modules\CRM\Models\LeadSource;
use App\Modules\CRM\Models\LostReason;
use App\Modules\CRM\Services\FollowupService;
use App\Modules\CRM\Services\LeadService;
use App\Modules\InstalledBase\Models\InstalledMachine;
use App\Modules\InstalledBase\Models\UpgradeOffer;
use App\Modules\InstalledBase\Services\InstalledBaseService;
use App\Modules\InstalledBase\Services\UpgradeOfferService;
use App\Modules\Masters\Actions\SeedCompanyDefaults;
use App\Modules\Masters\Enums\LedgerType;
use App\Modules\Masters\Models\AccountGroup;
use App\Modules\Masters\Models\Brand;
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
use App\Modules\Masters\Services\RateMaintenance;
use App\Modules\Shared\Models\ApprovalLevel;
use App\Modules\Shared\Models\Company;
use App\Modules\Shared\Models\Location;
use App\Modules\Shared\Rules\Gstin;
use App\Modules\Shared\Services\ApprovalService;
use App\Modules\Shared\Tenancy\TenantContext;
use App\Modules\Tenders\Enums\TenderStage;
use App\Modules\Tenders\Models\Tender;
use App\Modules\Tenders\Services\TenderService;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * A second demo company for the healthcare vertical (HC1): **Medisurge Healthcare Solutions**, a dealer of surgical and hospital equipment with ten branches
 * across India, selling to private and government hospitals and bidding in their tenders. Everything is made through the real services and approvals, at the
 * moments it "happened" (Carbon::withTestNow), so every screen has realistic history:
 *
 *  - 10 branches (Ahmedabad head office, Mumbai, New Delhi, Bengaluru, Chennai, Kolkata, Hyderabad, Lucknow, Jaipur, Patna);
 *  - 5 new logins (a tender executive and four regional BDEs) and the standard demo users made members;
 *  - 5 supplier principals (OEMs) with GSTIN, PAN, address, contact and bank details, 2 company bank accounts;
 *  - 60 hospitals as customers — 30 government (no GSTIN), 30 private (GSTIN) — six per branch;
 *  - 35 surgical and hospital products in 7 groups (OT, critical care, imaging, endoscopy, sterilisation, instruments, consumables) under 5 brands, approved;
 *  - 350 standard rates (every product at every branch, regional price differences), approved;
 *  - 80 leads (8 a branch) at every stage with their calls and planned follow-ups;
 *  - 60 tenders in every stage, with papers, EMD, competitors, results and supply orders; tenders over ₹25 lakh need a second approval (Management);
 *  - about 90 installed machines at the hospitals (ours and other makes, warranty, AMC / CMC) and 40 upgrade offers with buyback in every state (HC2).
 *
 * Every firm, person, number, GSTIN, PAN, bank account and tender reference is fictitious; GSTINs carry valid check characters so they pass validation.
 * GST rates are examples — check each HSN against the current notification before use. Never run this in production.
 */
class HealthcareDemoSeeder extends Seeder
{
    public const CODE = 'MSH';

    /** [code, name, city, state, GST state code, PIN, latitude, longitude, second city, its PIN] */
    private const BRANCHES = [
        ['AHD', 'Ahmedabad Head Office', 'Ahmedabad', 'Gujarat', '24', '380009', 23.0225, 72.5714, 'Mehsana', '384001'],
        ['MUM', 'Mumbai Branch', 'Mumbai', 'Maharashtra', '27', '400012', 19.0760, 72.8777, 'Nashik', '422001'],
        ['DEL', 'New Delhi Branch', 'New Delhi', 'Delhi', '07', '110029', 28.6139, 77.2090, 'Delhi', '110085'],
        ['BLR', 'Bengaluru Branch', 'Bengaluru', 'Karnataka', '29', '560034', 12.9716, 77.5946, 'Mysuru', '570001'],
        ['CHE', 'Chennai Branch', 'Chennai', 'Tamil Nadu', '33', '600010', 13.0827, 80.2707, 'Coimbatore', '641018'],
        ['KOL', 'Kolkata Branch', 'Kolkata', 'West Bengal', '19', '700020', 22.5726, 88.3639, 'Howrah', '711101'],
        ['HYD', 'Hyderabad Branch', 'Hyderabad', 'Telangana', '36', '500034', 17.3850, 78.4867, 'Warangal', '506002'],
        ['LKO', 'Lucknow Branch', 'Lucknow', 'Uttar Pradesh', '09', '226003', 26.8467, 80.9462, 'Kanpur', '208001'],
        ['JAI', 'Jaipur Branch', 'Jaipur', 'Rajasthan', '08', '302004', 26.9124, 75.7873, 'Ajmer', '305001'],
        ['PAT', 'Patna Branch', 'Patna', 'Bihar', '10', '800014', 25.5941, 85.1376, 'Gaya', '823001'],
    ];

    /** Regional price difference on the standard rate, in percent. */
    private const PRICE_FACTOR = ['AHD' => 0, 'MUM' => 2, 'DEL' => 2, 'BLR' => 1, 'CHE' => 1, 'KOL' => 3, 'HYD' => 1, 'LKO' => 3, 'JAI' => 2, 'PAT' => 4];

    private const PRIVATE_NAMES = [
        'Aarogyam', 'Sanjeevani', 'Navjeevan', 'Shubhlaxmi', 'Amrutam', 'Dhanvantari', 'Jeevandeep', 'Prakruti', 'Suraksha', 'Vatsalya', 'Medilink', 'Swasthya', 'Karuna', 'Niramaya',
        'Ayushman', 'Sushrut', 'Charak', 'Pranav', 'Mangalam', 'Sahyog', 'Vishwas', 'Samarpan', 'Mamta', 'Kalpataru', 'Jivika', 'Arunodaya', 'Sanjivini', 'Pragati', 'Shanti', 'Amar',
    ];

    private const PROSPECT_KINDS = ['Nursing Home', 'Eye & ENT Clinic', 'Diagnostic Centre', 'Ortho Hospital', 'Maternity Home', 'Surgical Hospital', 'Cancer Care Centre', 'Kidney Hospital'];

    private const DOCTORS = [
        'Dr. Mehul Shah', 'Dr. Priya Nair', 'Dr. Anil Gupta', 'Dr. Kavita Rao', 'Dr. Suresh Iyer', 'Dr. Neha Kulkarni', 'Dr. Rakesh Verma', 'Dr. Sunita Das', 'Dr. Imran Qureshi',
        'Dr. Lakshmi Menon', 'Dr. Vivek Joshi', 'Dr. Farah Khan', 'Dr. Ramesh Patil', 'Dr. Anjali Sinha', 'Dr. Gopal Reddy', 'Dr. Meena Banerjee',
    ];

    private const COMPETITORS = ['Apex Surgicals', 'Unicorn Biomedical', 'National Surgical Corporation', 'Sai Healthcare Solutions', 'Prime Medisystems', 'Galaxy Hospital Equipments'];

    private CarbonImmutable $today;

    public function run(): void
    {
        $this->today = CarbonImmutable::now()->startOfDay();

        // nobody may be "signed in" while another company is built: an earlier seeder's acting user is not a member of it, and the tenant checks run as them
        Auth::forgetGuards();
        app(TenantContext::class)->flush();

        $company = Company::withoutGlobalScopes()->firstOrCreate(['code' => self::CODE], [
            'name' => 'Medisurge Healthcare Solutions Pvt Ltd', 'legal_name' => 'Medisurge Healthcare Solutions Pvt Ltd', 'status' => 'active', 'base_currency' => 'INR',
            'financial_year_start_month' => 4, 'gstin' => $this->gstin('24', 'AAACM4321H'), 'pan' => 'AAACM4321H', 'state' => 'Gujarat', 'state_code' => '24',
            'city' => 'Ahmedabad', 'pin_code' => '380009', 'email' => 'info@medisurge.test', 'phone' => '079-46000000',
        ]);

        if (Item::withoutGlobalScopes()->where('company_id', $company->id)->exists()) {
            return;   // already seeded
        }

        $locations = [];
        foreach (self::BRANCHES as [$code, $name, $city, $state, $stateCode, $pin, $lat, $lng]) {
            $locations[$code] = $this->location($company, $code, $name, $city, $state, $stateCode, $pin, $lat, $lng);
        }

        app(SeedCompanyDefaults::class)->run($company);
        $this->masters($company);
        $this->users($company, $locations);

        app(TenantContext::class)->withCompany($company->id, function () use ($company, $locations) {
            $this->approvalLevels($company);
            $this->suppliersAndBanks();
            $hospitals = $this->hospitals();
            $this->items();
            $this->rates($locations);
            $this->leads($locations);
            $this->tenders($locations, $hospitals);
            $machines = $this->installedBase($locations, $hospitals);
            $this->upgradeOffers($locations, $machines);
        });
    }

    // ---- company set-up --------------------------------------------------------------------------------------------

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

        foreach ([['SAL', 'Sales'], ['TEN', 'Tender Cell'], ['SRV', 'Service & Installation'], ['ACC', 'Accounts'], ['PUR', 'Purchase'], ['MGT', 'Management']] as [$code, $name]) {
            $make(Department::class, ['code' => $code, 'name' => $name]);
        }

        foreach ([['RSM', 'Regional Sales Manager'], ['BDE', 'Business Development Executive'], ['TEX', 'Tender Executive'], ['BME', 'Biomedical Service Engineer']] as [$code, $name]) {
            $make(Designation::class, ['code' => $code, 'name' => $name]);
        }

        $root = $make(ItemGroup::class, ['code' => 'MED', 'name' => 'Medical & Surgical Equipment']);

        foreach ([['OT', 'Operation Theatre Equipment'], ['CC', 'Critical Care'], ['IMG', 'Imaging & Diagnostics'], ['ENDO', 'Endoscopy & Laparoscopy'], ['STR', 'Sterilisation'], ['SUR', 'Surgical Instruments'], ['CON', 'Surgical Consumables']] as [$code, $name]) {
            $make(ItemGroup::class, ['code' => $code, 'name' => $name, 'parent_id' => $root->getKey()]);
        }
    }

    /** @param  array<string, Location>  $locations */
    private function users(Company $company, array $locations): void
    {
        // the standard demo users also work for this company, at every branch
        $members = ['admin', 'companyadmin', 'approver', 'purchase', 'inventory', 'accounts', 'operations', 'manager', 'finance', 'management', 'hr'];

        foreach ($members as $who) {
            $user = User::query()->where('email', "{$who}@zenvanta.test")->first();
            $user === null || DB::table('company_user')->updateOrInsert(['company_id' => $company->id, 'user_id' => $user->id], ['all_locations' => true, 'created_at' => now(), 'updated_at' => now()]);
        }

        // [name, e-mail, role, branch codes (null = every branch)]
        $new = [
            ['Tara Tender Cell', 'tender@zenvanta.test', 'Tender Executive', null],
            ['Arjun BDE North', 'bde.north@zenvanta.test', 'BDE / Field Salesperson', ['DEL', 'LKO', 'JAI']],
            ['Kavya BDE South', 'bde.south@zenvanta.test', 'BDE / Field Salesperson', ['BLR', 'CHE', 'HYD']],
            ['Sourav BDE East', 'bde.east@zenvanta.test', 'BDE / Field Salesperson', ['KOL', 'PAT']],
            ['Rohan BDE West', 'bde.west@zenvanta.test', 'BDE / Field Salesperson', ['AHD', 'MUM']],
        ];

        foreach ($new as [$name, $email, $role, $branches]) {
            $user = User::query()->firstOrCreate(['email' => $email], ['name' => $name, 'password' => 'password', 'default_company_id' => $company->id, 'is_active' => true]);
            $user->syncRoles([$role]);
            DB::table('company_user')->updateOrInsert(['company_id' => $company->id, 'user_id' => $user->id], ['all_locations' => $branches === null, 'created_at' => now(), 'updated_at' => now()]);

            if ($branches !== null) {
                $user->locations()->syncWithoutDetaching(array_map(fn (string $code) => $locations[$code]->id, $branches));
            }
        }
    }

    /** Tender bids: the branch's sales manager approves every bid; a bid of ₹25 lakh or more also goes to Management. */
    private function approvalLevels(Company $company): void
    {
        foreach ([[1, 'Sales manager', 'Sales Manager', null], [2, 'Management (₹25 lakh and above)', 'Management', '2500000']] as [$level, $name, $role, $from]) {
            ApprovalLevel::query()->create([
                'company_id' => $company->id, 'document_type' => 'tender', 'level' => $level, 'name' => $name, 'approver_role' => $role, 'due_hours' => 24, 'amount_from' => $from,
            ]);
        }

        // upgrade offers (HC2) are graded by the buyback: the sales manager always, Accounts as well for a buyback of ₹1 lakh or more
        foreach ([[1, 'Sales manager', 'Sales Manager', null], [2, 'Accounts (buyback ₹1 lakh and above)', 'Accounts User', '100000']] as [$level, $name, $role, $from]) {
            ApprovalLevel::query()->create([
                'company_id' => $company->id, 'document_type' => 'upgrade_offer', 'level' => $level, 'name' => $name, 'approver_role' => $role, 'due_hours' => 24, 'amount_from' => $from,
            ]);
        }
    }

    // ---- ledgers -----------------------------------------------------------------------------------------------------

    private function suppliersAndBanks(): void
    {
        $accounts = $this->user('accounts');   // Accounts onboards the principals: only it may keep their bank details
        $approver = $this->user('approver');

        // [name, state code, city, PIN, PAN, contact, designation, mobile, e-mail, bank, branch, account number, IFSC, lead time, brand]
        $principals = [
            ['Surgitech Medical Systems Pvt Ltd', '24', 'Ahmedabad', '382445', 'AAACS7001K', 'Hiren Desai', 'Sales Head (West)', '9825070011', 'sales@surgitech.test', 'HDFC Bank', 'Vatva', '50200070011001', 'HDFC0000701', '21'],
            ['Lifeline Critical Care India Pvt Ltd', '27', 'Pune', '411019', 'AAACL7002M', 'Sneha Joshi', 'Key Account Manager', '9822070022', 'orders@lifelinecc.test', 'ICICI Bank', 'Pimpri', '007005070022', 'ICIC0000702', '30'],
            ['Opticare Endosurgery Pvt Ltd', '29', 'Bengaluru', '560058', 'AAACO7003N', 'Ravi Shankar', 'Channel Manager', '9845070033', 'channel@opticare.test', 'Axis Bank', 'Peenya', '917020070033003', 'UTIB0000703', '45'],
            ['Meditron Imaging Systems Ltd', '06', 'Gurugram', '122016', 'AAACM7004P', 'Amit Malhotra', 'Dealer Manager (North)', '9811070044', 'dealers@meditron.test', 'State Bank of India', 'Udyog Vihar', '30070070044', 'SBIN0007004', '60'],
            ['Steriline Healthcare Equipments Pvt Ltd', '33', 'Chennai', '600058', 'AAACS7005Q', 'Karthik Subramanian', 'Sales Manager', '9840070055', 'sales@steriline.test', 'Indian Bank', 'Ambattur', '6070070055', 'IDIB000A705', '28'],
        ];

        foreach ($principals as [$name, $state, $city, $pin, $pan, $person, $role, $mobile, $email, $bank, $branch, $number, $ifsc, $lead]) {
            $ledger = $this->ledger(LedgerType::Supplier, $accounts, [
                'group' => '2230', 'name' => $name, 'legal_name' => $name, 'gstin' => $this->gstin($state, $pan), 'pan' => $pan, 'email' => $email, 'phone' => '',
                'credit_days' => '45', 'lead_time_days' => $lead, 'payment_preferences' => ['NEFT', 'RTGS'],
            ], [
                'addresses' => $this->address($state, 'Plot '.(10 + (int) substr($pin, -2)).', Industrial Estate', $city, $pin),
                'contacts' => [['id' => '', 'name' => $person, 'designation' => $role, 'phone' => '', 'mobile' => $mobile, 'email' => $email, 'is_primary' => true]],
                'bank' => ['bank_name' => $bank, 'branch' => $branch, 'account_holder' => $name, 'account_type' => 'current', 'account_number' => $number, 'ifsc' => $ifsc],
            ]);
            $this->approveLedger($ledger, $accounts, $approver);
        }

        foreach ([
            ['HDFC Bank – Current A/c 4021', 'HDFC Bank', 'Navrangpura, Ahmedabad', '50200040210001', 'HDFC0000402'],
            ['State Bank of India – Current A/c 7713', 'State Bank of India', 'Ashram Road, Ahmedabad', '30077130000', 'SBIN0007713'],
        ] as [$name, $bank, $branch, $number, $ifsc]) {
            $ledger = $this->ledger(LedgerType::Bank, $accounts, ['group' => '1110', 'name' => $name], ['bank' => [
                'bank_name' => $bank, 'branch' => $branch, 'account_holder' => 'Medisurge Healthcare Solutions Pvt Ltd', 'account_type' => 'current', 'account_number' => $number, 'ifsc' => $ifsc,
            ]]);
            $this->approveLedger($ledger, $accounts, $approver);
        }
    }

    /**
     * Six hospitals a branch: three government (no GSTIN, 90 days credit) and three private (GSTIN, 30–60 days, a credit limit).
     *
     * @return array<string, array{government: list<Ledger>, private: list<Ledger>}>
     */
    private function hospitals(): array
    {
        $accounts = $this->user('accounts');
        $approver = $this->user('approver');
        $out = [];
        $n = 0;

        foreach (self::BRANCHES as $b => [$code, , $city, , $state, $pin, , , $city2, $pin2]) {
            $government = [
                ["Government Medical College & Hospital, {$city}", $city, $pin],
                ["Government District Hospital, {$city2}", $city2, $pin2],
                ["Municipal General Hospital, {$city}", $city, $pin],
            ];

            foreach ($government as $g => [$name, $where, $postcode]) {
                $n++;
                $ledger = $this->ledger(LedgerType::Customer, $accounts, [
                    'group' => '1160', 'name' => $name, 'customer_kind' => 'b2c', 'email' => 'purchase'.$n.'@govhospital.test', 'credit_days' => '90', 'payment_preferences' => ['NEFT'],
                ], [
                    'addresses' => $this->address($state, 'Hospital Campus, Civil Lines', $where, $postcode),
                    'contacts' => [['id' => '', 'name' => self::DOCTORS[$n % count(self::DOCTORS)], 'designation' => $g === 0 ? 'Medical Superintendent' : 'Stores & Purchase Officer', 'phone' => '', 'mobile' => $this->mobile(100 + $n), 'email' => '', 'is_primary' => true]],
                ]);
                $this->approveLedger($ledger, $accounts, $approver);
                $out[$code]['government'][] = $ledger;
            }

            foreach (['Multispeciality Hospital', 'Heart & Trauma Centre', 'Women & Child Hospital'] as $p => $kind) {
                $n++;
                $prefix = self::PRIVATE_NAMES[($b * 3 + $p) % count(self::PRIVATE_NAMES)];
                $name = "{$prefix} {$kind}, {$city}";
                $pan = 'AAB'.($p === 2 ? 'T' : 'C').$prefix[0].sprintf('%04d', 2000 + $n).'L';
                $ledger = $this->ledger(LedgerType::Customer, $accounts, [
                    'group' => '1160', 'name' => $name, 'legal_name' => "{$prefix} Healthcare ".($p === 2 ? 'Trust' : 'Pvt Ltd'), 'customer_kind' => 'b2b',
                    'gstin' => $this->gstin($state, $pan), 'pan' => $pan, 'email' => 'biomedical'.$n.'@'.strtolower($prefix).'hospital.test',
                    'credit_days' => $p === 0 ? '45' : '30', 'credit_limit' => (string) (1500000 * ($p + 1)), 'payment_preferences' => ['NEFT', 'CHEQUE'],
                ], [
                    'addresses' => $this->address($state, ($n * 7).', Hospital Road', $city, $pin),
                    'contacts' => [['id' => '', 'name' => self::DOCTORS[($n + 5) % count(self::DOCTORS)], 'designation' => $p === 1 ? 'Head of Biomedical Engineering' : 'Purchase Manager', 'phone' => '', 'mobile' => $this->mobile(200 + $n), 'email' => '', 'is_primary' => true]],
                ]);
                $this->approveLedger($ledger, $accounts, $approver);
                $out[$code]['private'][] = $ledger;
            }
        }

        return $out;
    }

    // ---- products and prices -----------------------------------------------------------------------------------------

    /**
     * The catalogue: [code, name, group, base unit, HSN, GST %, standard cost (₹, per base unit), standard price (₹), brand].
     *
     * @return list<array{0: string, 1: string, 2: string, 3: string, 4: string, 5: string, 6: string, 7: string, 8: string}>
     */
    public static function catalogue(): array
    {
        return [
            ['MSH-OT-001', 'Electro-Hydraulic OT Table (C-arm compatible)', 'OT', 'NOS', '94029010', '5', '385000', '525000', 'SURGITECH'],
            ['MSH-OT-002', 'LED OT Light Twin Dome 160K + 120K Lux', 'OT', 'NOS', '94054090', '18', '265000', '365000', 'SURGITECH'],
            ['MSH-OT-003', 'Electrosurgical Generator 400 W with Vessel Sealing', 'OT', 'NOS', '90189031', '5', '210000', '295000', 'SURGITECH'],
            ['MSH-OT-004', 'Anaesthesia Workstation with Ventilator', 'OT', 'NOS', '90192010', '5', '980000', '1350000', 'LIFELINE'],
            ['MSH-OT-005', 'High Vacuum Surgical Suction Apparatus', 'OT', 'NOS', '90189099', '5', '28000', '42000', 'SURGITECH'],
            ['MSH-OT-006', 'Modular OT Ceiling Pendant (Double Arm)', 'OT', 'NOS', '94029090', '18', '410000', '560000', 'SURGITECH'],
            ['MSH-CC-001', 'Multipara Patient Monitor 12.1 inch', 'CC', 'NOS', '90181990', '5', '72000', '105000', 'LIFELINE'],
            ['MSH-CC-002', 'ICU Ventilator (Invasive + NIV)', 'CC', 'NOS', '90192090', '5', '920000', '1250000', 'LIFELINE'],
            ['MSH-CC-003', 'Biphasic Defibrillator with AED', 'CC', 'NOS', '90189099', '5', '185000', '255000', 'LIFELINE'],
            ['MSH-CC-004', 'Volumetric Infusion Pump', 'CC', 'NOS', '90183990', '5', '38000', '56000', 'LIFELINE'],
            ['MSH-CC-005', 'Syringe Infusion Pump', 'CC', 'NOS', '90183990', '5', '26000', '39000', 'LIFELINE'],
            ['MSH-CC-006', 'ICU Bed 5-Function Motorised', 'CC', 'NOS', '94029090', '5', '145000', '198000', 'SURGITECH'],
            ['MSH-CC-007', 'ECG Machine 12-Channel with Interpretation', 'CC', 'NOS', '90181100', '5', '62000', '89000', 'LIFELINE'],
            ['MSH-CC-008', 'Tabletop Pulse Oximeter', 'CC', 'NOS', '90181990', '5', '9500', '15500', 'LIFELINE'],
            ['MSH-IMG-001', 'Mobile C-Arm Image Intensifier', 'IMG', 'NOS', '90221490', '5', '1850000', '2450000', 'MEDITRON'],
            ['MSH-IMG-002', 'Colour Doppler Ultrasound with 4 Probes', 'IMG', 'NOS', '90181210', '5', '1450000', '1950000', 'MEDITRON'],
            ['MSH-IMG-003', 'Portable X-Ray Unit 100 mA', 'IMG', 'NOS', '90221420', '5', '520000', '725000', 'MEDITRON'],
            ['MSH-END-001', 'Full HD Laparoscopy Tower', 'ENDO', 'SET', '90189099', '5', '1650000', '2250000', 'OPTICARE'],
            ['MSH-END-002', 'Laparoscopic Hand Instrument Set (25 pcs)', 'ENDO', 'SET', '90189099', '5', '145000', '210000', 'OPTICARE'],
            ['MSH-END-003', 'Flexible Video Gastroscope', 'ENDO', 'NOS', '90189099', '5', '1250000', '1690000', 'OPTICARE'],
            ['MSH-END-004', 'CO2 Insufflator 40 L/min', 'ENDO', 'NOS', '90189099', '5', '260000', '355000', 'OPTICARE'],
            ['MSH-STR-001', 'Horizontal Steam Autoclave 250 L', 'STR', 'NOS', '84192010', '5', '485000', '650000', 'STERILINE'],
            ['MSH-STR-002', 'Hydrogen Peroxide Plasma Sterilizer 100 L', 'STR', 'NOS', '84192090', '18', '1150000', '1550000', 'STERILINE'],
            ['MSH-STR-003', 'Instrument Washer Disinfector', 'STR', 'NOS', '84192090', '18', '690000', '920000', 'STERILINE'],
            ['MSH-SUR-001', 'General Surgery Instrument Set (90 pcs)', 'SUR', 'SET', '90189099', '5', '98000', '142000', 'STERILINE'],
            ['MSH-SUR-002', 'Orthopaedic Battery Drill & Saw System', 'SUR', 'SET', '90189099', '5', '380000', '520000', 'SURGITECH'],
            ['MSH-SUR-003', 'Caesarean Section Instrument Set', 'SUR', 'SET', '90189099', '5', '42000', '62000', 'STERILINE'],
            ['MSH-SUR-004', 'Neurosurgery Operating Microscope', 'SUR', 'NOS', '90118000', '5', '1950000', '2650000', 'OPTICARE'],
            ['MSH-CON-001', 'Absorbable Suture Polyglactin 2-0 (box of 12)', 'CON', 'BOX', '30061010', '5', '2100', '3200', 'STERILINE'],
            ['MSH-CON-002', 'Disposable Skin Stapler 35 W', 'CON', 'NOS', '90189099', '5', '650', '1050', 'STERILINE'],
            ['MSH-CON-003', 'Disposable Electrosurgical Pencil', 'CON', 'NOS', '90189031', '5', '180', '320', 'SURGITECH'],
            ['MSH-CON-004', 'Sterile Surgical Gloves (box of 50 pairs)', 'CON', 'BOX', '40151100', '5', '1450', '2150', 'STERILINE'],
            ['MSH-CON-005', 'Disposable Laparoscopic Trocar 10 mm', 'CON', 'NOS', '90189099', '5', '1350', '2100', 'OPTICARE'],
            ['MSH-CON-006', 'Sterile SMS Surgical Gown (box of 10)', 'CON', 'BOX', '62101000', '5', '1650', '2400', 'STERILINE'],
            ['MSH-CON-007', 'Bone Cement 40 g with Gentamicin', 'CON', 'NOS', '30064000', '5', '1800', '2900', 'SURGITECH'],
        ];
    }

    private function items(): void
    {
        $purchase = $this->user('purchase');
        $inventory = $this->user('inventory');
        $accounts = $this->user('accounts');
        $items = app(ItemService::class);
        $workflow = app(ItemWorkflow::class);

        $brands = [];
        foreach ([['SURGITECH', 'Surgitech'], ['LIFELINE', 'Lifeline'], ['OPTICARE', 'Opticare'], ['MEDITRON', 'Meditron'], ['STERILINE', 'Steriline']] as [$code, $name]) {
            $brands[$code] = Brand::query()->create(['code' => $code, 'name' => $name])->id;
        }

        foreach (self::catalogue() as [$code, $name, $group, $unit, $hsn, $gst, $cost, , $brand]) {
            $item = $items->savePurchaseStage(null, [
                'item' => [
                    'name' => $name, 'description' => '', 'item_group_id' => (string) ItemGroup::query()->where('code', $group)->value('id'),
                    'base_unit_id' => (string) Unit::query()->where('code', $unit)->value('id'), 'po_tolerance_percent' => '0', 'hsn_code' => $hsn, 'gst_rate' => $gst,
                    'brand_id' => (string) $brands[$brand], 'standard_cost' => $cost,
                ],
                'uoms' => [],
            ], $purchase);
            $workflow->sendToInventory($item, $purchase);
            $items->saveInventoryStage($item->fresh(), ['inventory' => ['code' => $code], 'aliases' => [], 'locations' => []], $inventory);
            $workflow->submit($item->fresh(), $inventory);
            $workflow->approve($item->fresh(), $accounts, 'HSN, GST rate and the principal’s cost checked');
        }
    }

    /** @param  array<string, Location>  $locations */
    private function rates(array $locations): void
    {
        $accounts = $this->user('accounts');
        $approver = $this->user('approver');
        $maintenance = app(RateMaintenance::class);
        $approvals = app(ApprovalService::class);
        $from = $this->today->month >= 4 ? $this->today->setDate($this->today->year, 4, 1) : $this->today->setDate($this->today->year - 1, 4, 1);

        foreach (self::catalogue() as [$code, , , , , , , $price]) {
            $item = Item::query()->where('code', $code)->firstOrFail();

            foreach ($locations as $branch => $location) {
                $rate = $maintenance->save(null, ['rate' => [
                    'item_id' => (string) $item->id, 'location_id' => (string) $location->id, 'unit_id' => (string) $item->base_unit_id, 'price_list_id' => '',
                    'rate' => bcdiv(bcmul($price, (string) (100 + self::PRICE_FACTOR[$branch]), 2), '100', 0), 'effective_from' => $from->toDateString(), 'effective_to' => '', 'remarks' => '',
                ]], $accounts);
                $approvals->submit($rate, $accounts);
                $approvals->approve($rate->fresh(), $approver, 'As per the FY price circular');
            }
        }
    }

    // ---- leads ---------------------------------------------------------------------------------------------------------

    /** @param  array<string, Location>  $locations */
    private function leads(array $locations): void
    {
        $leads = app(LeadService::class);
        $followups = app(FollowupService::class);
        $catalogue = self::catalogue();
        $sources = ['REFERENCE', 'INDIAMART', 'FIELD', 'WEBSITE', 'TELECALLER', 'JUSTDIAL', 'REFERENCE', 'FIELD'];
        $source = fn (string $code) => (string) LeadSource::query()->where('code', $code)->value('id');
        $outcome = fn (string $code) => (string) FollowupOutcome::query()->where('code', $code)->value('id');
        $lostReason = fn (string $code) => (int) LostReason::query()->where('code', $code)->value('id');
        $n = 0;

        foreach (self::BRANCHES as $b => [$code, , $city, , , $pin]) {
            $owner = $this->bdeFor($code);

            foreach (self::PROSPECT_KINDS as $k => $kind) {
                $n++;
                $prefix = self::PRIVATE_NAMES[($n * 7 + $b) % count(self::PRIVATE_NAMES)];
                $daysAgo = 2 + (($n * 5) % 40);
                $first = $catalogue[($n * 3) % count($catalogue)];
                $second = $catalogue[($n * 3 + 11) % count($catalogue)];
                $qty = 1 + ($n % 3);
                $value = bcadd(bcmul($first[7], (string) $qty, 0), $second[7], 0);
                $interests = [
                    ['id' => '', 'item_id' => (string) Item::query()->where('code', $first[0])->value('id'), 'description' => '', 'quantity' => (string) $qty, 'unit_id' => ''],
                    ['id' => '', 'item_id' => (string) Item::query()->where('code', $second[0])->value('id'), 'description' => '', 'quantity' => '1', 'unit_id' => ''],
                ];

                $lead = $this->at($this->today->subDays($daysAgo)->setTime(10 + ($n % 6), 15), fn () => $leads->create([
                    'lead' => [
                        'location_id' => (string) $locations[$code]->id, 'lead_source_id' => $source($sources[$k]), 'name' => "{$prefix} {$kind}", 'mobile' => $this->mobile(500 + $n),
                        'contact_person' => self::DOCTORS[$n % count(self::DOCTORS)], 'email' => 'contact'.$n.'@'.strtolower($prefix).'care.test', 'city' => $city, 'pin_code' => $pin,
                        'requirement' => "Planning a new OT / ICU wing: {$first[1]} ×{$qty} and {$second[1]}; asked for the price, warranty and CMC terms",
                        'expected_value' => $value,
                    ],
                    'interests' => $interests,
                ], $owner));

                // where it got to: 0–1 new, 2–3 contacted with a visit planned, 4–5 qualified with a demo planned, 6 lost, 7 a call planned
                $story = $n % 8;
                $contactAt = $this->today->subDays($daysAgo - 1)->setTime(11, 30);

                if (in_array($story, [2, 3, 4, 5], true)) {
                    $this->at($contactAt, fn () => $followups->log($lead->fresh(), ['log' => [
                        'type' => 'call', 'outcome_id' => $outcome($story >= 4 ? 'INTERESTED' : 'MEETING_FIXED'), 'notes' => 'Spoke to the doctor; wants a visit with the brochure and a budgetary quote',
                        'next_at' => $this->today->addDays(1 + $n % 6)->setTime(11, 0)->format('Y-m-d\TH:i'), 'next_type' => 'visit',
                    ]], $owner));
                }

                if (in_array($story, [4, 5], true)) {
                    $this->at($contactAt->addMinutes(10), fn () => $leads->changeStage($lead->fresh(), LeadStage::Qualified, $owner, 'Budget sanctioned; decision in this quarter'));
                } elseif ($story === 6) {
                    $this->at($contactAt, fn () => $leads->changeStage($lead->fresh(), LeadStage::Lost, $owner, 'Went with the incumbent dealer’s lower price', $lostReason('PRICE')));
                } elseif ($story === 7) {
                    $this->at($contactAt, fn () => $followups->schedule($lead->fresh(), ['plan' => [
                        'scheduled_at' => $this->today->addDays($n % 4)->setTime(16, 0)->format('Y-m-d\TH:i'), 'type' => 'call', 'assigned_to' => '', 'notes' => 'Call back about the demo date',
                    ]], $owner));
                }
            }
        }
    }

    // ---- tenders -------------------------------------------------------------------------------------------------------

    /**
     * Sixty tenders, six a branch, in every stage. Older tenders went through the whole story at its own moments: entered, prepared, papers ticked, EMD and fee
     * paid, approved (Management too for ₹25 lakh and above), submitted the day before closing, evaluated and decided, the EMD refunded weeks later.
     *
     * @param  array<string, Location>  $locations
     * @param  array<string, array{government: list<Ledger>, private: list<Ledger>}>  $hospitals
     */
    private function tenders(array $locations, array $hospitals): void
    {
        $service = app(TenderService::class);
        $approvals = app(ApprovalService::class);
        $manager = $this->user('manager');
        $management = $this->user('management');
        $accounts = $this->user('accounts');
        $cell = $this->user('tender');
        $catalogue = self::catalogue();

        // stage reached for each of the six tenders of a branch, rotated so every branch has a mix
        $plan = ['identified', 'preparing', 'won', 'financial', 'lost', 'submitted', 'technical', 'won', 'preparing_pending', 'disqualified', 'no_bid', 'cancelled', 'won', 'lost', 'identified'];
        $govTypes = ['government_hospital', 'medical_college', 'municipal'];
        $titles = [
            'Supply, installation and commissioning of %s for the new OT complex', 'Rate contract for %s and allied equipment (2 years)', 'Procurement of %s under the state health mission',
            'Upgrade of the ICU: %s with 3 years warranty and 5 years CMC', 'Purchase of %s for the trauma centre',
        ];
        $n = 0;

        $approve = function (Tender $tender, User $maker) use ($approvals, $manager, $management) {
            $approvals->submit($tender->fresh(), $maker);
            $approvals->approve($tender->fresh(), $manager, 'Margins and compliance checked');

            if ($tender->fresh()->isPendingApproval()) {
                $approvals->approve($tender->fresh(), $management, 'Approved: strategic account');
            }
        };

        foreach (self::BRANCHES as $b => [$code]) {
            $maker = $b % 2 === 0 ? $cell : $this->bdeFor($code);

            for ($i = 0; $i < 6; $i++) {
                $n++;
                $target = $plan[($b * 6 + $i) % count($plan)];
                $government = $n % 3 !== 0;
                $buyer = $government ? $hospitals[$code]['government'][$i % 3] : $hospitals[$code]['private'][$i % 3];
                $lines = [];
                $estimate = '0';

                foreach ([($n * 5) % 35, ($n * 5 + 9) % 35, ($n * 5 + 17) % 35] as $k => $index) {
                    if ($k === 2 && $n % 2 === 0) {
                        continue;   // some tenders ask for two items, some three
                    }

                    [$itemCode, $itemName, , , , , , $price] = $catalogue[$index];
                    $item = Item::query()->where('code', $itemCode)->firstOrFail();
                    $qty = (string) (bccomp($price, '500000', 0) > 0 ? 1 + $n % 2 : 2 + $n % 5);
                    $rate = bcdiv(bcmul($price, (string) (100 + self::PRICE_FACTOR[$code] - 3 - $n % 5), 2), '100', 0);   // a sharper price than the list for a tender
                    $lines[] = ['item_id' => (string) $item->id, 'unit_id' => (string) $item->base_unit_id, 'quantity' => $qty, 'rate' => $rate, 'make_model' => ucfirst(strtolower($catalogue[$index][8])).' '.$itemCode, 'specification' => 'Complies in full; 3 years warranty, 5 years CMC'];
                    $estimate = bcadd($estimate, bcmul($price, $qty, 0), 0);
                }

                $mainItem = $catalogue[($n * 5) % 35][1];
                $emd = bccomp($estimate, '1000000', 0) >= 0 ? bcmul(bcdiv(bcmul($estimate, '2', 0), '100000', 0), '1000', 0) : '0';   // 2 % of the estimate, in thousands
                $mode = $emd === '0' ? '' : ['bg', 'dd', 'online', 'exempt'][$n % 4];
                $input = [
                    'location_id' => (string) $locations[$code]->id, 'portal' => $government ? ['gem', 'state', 'cppp', 'gem'][$n % 4] : ['hospital', 'email'][$n % 2],
                    'reference_no' => $government ? sprintf('GEM/2026/B/%07d', 4100000 + $n * 137) : sprintf('RFQ/%s/%03d', $code, $n),
                    'buyer_type' => $government ? $govTypes[$n % 3] : ($n % 2 === 0 ? 'trust_hospital' : 'private_hospital'),
                    'buyer_ledger_id' => (string) $buyer->id, 'buyer_name' => $government ? 'Medical Superintendent, '.$buyer->name : 'Purchase Committee, '.$buyer->name,
                    'department' => ['Anaesthesiology', 'Critical Care', 'General Surgery', 'Radiology', 'CSSD', 'Orthopaedics'][$n % 6],
                    'place_of_supply' => '', 'title' => sprintf($titles[$n % count($titles)], $mainItem), 'owner_id' => (string) $maker->id,
                    'estimated_value' => $estimate, 'emd_amount' => $emd, 'emd_mode' => $mode, 'tender_fee' => $government && $n % 2 === 0 ? '1180' : '',
                    'scope' => 'Delivery within 45 days of the supply order; installation, demonstration and training of staff; 3 years comprehensive warranty followed by 5 years CMC.',
                    'items' => $lines,
                ];

                $this->tender($service, $approve, $accounts, $maker, $target, $input, $n);
            }
        }
    }

    /**
     * Take one tender through its story up to `$target`.
     *
     * @param  \Closure(Tender, User): void  $approve
     * @param  array<string, mixed>  $input
     */
    private function tender(TenderService $service, \Closure $approve, User $accounts, User $maker, string $target, array $input, int $n): void
    {
        $open = in_array($target, ['identified', 'preparing', 'preparing_pending'], true);

        // an open tender was found a few days ago and closes soon (some within the week); a decided one was found months ago
        $found = $open ? $this->today->subDays(3 + $n % 6)->setTime(10, 0) : $this->today->subDays(70 + ($n * 3) % 80)->setTime(10, 0);
        $due = $open ? $this->today->addDays(2 + ($n * 3) % 20)->setTime(15, 0) : $found->addDays(14)->setTime(15, 0);
        $input += ['published_on' => $found->subDay()->toDateString(), 'prebid_at' => $found->addDay()->setTime(15, 0)->format('Y-m-d\TH:i'), 'due_at' => $due->format('Y-m-d\TH:i'),
            'opens_at' => $due->addDay()->setTime(11, 0)->format('Y-m-d\TH:i')];

        $tender = $this->at($found, fn () => $service->create($input, $maker));

        if ($target === 'identified') {
            return;
        }

        if ($target === 'no_bid') {
            $this->at($found->addDays(2), fn () => $service->move($tender, TenderStage::NoBid, ['note' => 'The specification favours one make we do not represent'], $maker));

            return;
        }

        $this->at($found->addDay(), fn () => $service->move($tender, TenderStage::Preparing, ['note' => 'Go: specification matches our principal’s model'], $maker));

        if ($target === 'cancelled') {
            $this->at($found->addDays(8), fn () => $service->move($tender, TenderStage::Cancelled, ['note' => 'The buyer cancelled the tender; a re-tender is expected next quarter'], $maker));

            return;
        }

        // the papers, the EMD and the fee
        $this->at($found->addDays(2)->setTime(12, 0), function () use ($service, $tender, $maker, $accounts, $target) {
            foreach ($tender->fresh()->checklist as $k => $paper) {
                if ($target !== 'preparing' || $k < 6) {
                    $service->tick($tender->fresh(), $paper->id, true, $maker);
                }
            }

            $fresh = $tender->fresh();

            if ($fresh->emd_state === 'to_pay') {
                $service->recordEmd($fresh, 'paid', [
                    'on' => now()->toDateString(), 'reference' => ($fresh->emd_mode === 'bg' ? 'BG/HDFC/' : 'DD/SBI/').(700000 + $fresh->id),
                    'valid_until' => now()->addMonths(9)->toDateString(),
                ], $accounts);
            }

            if (bccomp((string) $fresh->tender_fee, '0', 2) > 0) {
                $service->recordEmd($tender->fresh(), 'fee', ['on' => now()->toDateString()], $accounts);
            }
        });

        if ($target === 'preparing') {
            return;   // still collecting papers
        }

        if ($target === 'preparing_pending') {
            $this->at($found->addDays(2)->setTime(16, 0), fn () => app(ApprovalService::class)->submit($tender->fresh(), $maker));

            return;   // waiting for approval
        }

        $this->at($found->addDays(3)->setTime(11, 0), fn () => $approve($tender, $maker));
        $this->at($due->subDay()->setTime(17, 30), fn () => $service->move($tender, TenderStage::Submitted, ['submitted_at' => now()->format('Y-m-d\TH:i')], $maker));

        if ($target === 'submitted') {
            return;
        }

        $this->at($due->addDays(3), fn () => $service->move($tender, TenderStage::Technical, ['note' => 'Technical bids opened; samples demonstrated'], $maker));

        if ($target === 'disqualified') {
            $this->at($due->addDays(9), fn () => $service->move($tender, TenderStage::Disqualified, ['note' => 'Technically disqualified: the turnover certificate was for an older year'], $maker));
            $this->refund($service, $tender, $accounts, $due->addDays(40));

            return;
        }

        if ($target === 'technical') {
            return;
        }

        $win = $target === 'won';
        $bid = (string) $tender->fresh()->bid_total;
        $this->at($due->addDays(8), function () use ($service, $tender, $maker, $n, $bid) {
            foreach ([0, 1, 2] as $k) {
                $service->addBidder($tender->fresh(), [
                    'name' => self::COMPETITORS[($n + $k) % count(self::COMPETITORS)], 'quoted_value' => bcdiv(bcmul($bid, (string) (96 + $k * 4 + $n % 3), 2), '100', 2),
                    'qualified' => $k !== 2,
                ], $maker);
            }
        });

        $rank = $win ? '1' : (string) (2 + $n % 2);
        $l1 = $win ? [] : ['l1_bidder' => self::COMPETITORS[$n % count(self::COMPETITORS)], 'l1_value' => bcdiv(bcmul($bid, '96', 2), '100', 2)];
        $this->at($due->addDays(12), fn () => $service->move($tender, TenderStage::Financial, ['our_rank' => $rank, 'note' => 'Price bids opened on the portal'] + $l1, $maker));

        if ($target === 'financial') {
            return;
        }

        if ($target === 'lost') {
            $this->at($due->addDays(20), fn () => $service->move($tender, TenderStage::Lost, ['note' => "L{$rank}: the L1 quoted about 4 % lower with a cheaper model"], $maker));
            $this->refund($service, $tender, $accounts, $due->addDays(45));

            return;
        }

        $this->at($due->addDays(22), fn () => $service->move($tender, TenderStage::Won, [
            'award_reference' => sprintf('SO/%d/%04d', now()->year, 300 + $n), 'award_date' => now()->toDateString(), 'award_value' => $bid,
            'deliver_by' => now()->addDays(45)->toDateString(), 'pbg_amount' => bcdiv(bcmul($bid, '3', 2), '100', 0), 'pbg_valid_until' => now()->addMonths(39)->toDateString(),
            'note' => 'Supply order received; delivery and installation to be planned',
        ], $maker));
        $this->refund($service, $tender, $accounts, $due->addDays(60));
    }

    // ---- installed base and upgrade offers (HC2) --------------------------------------------------------------------------

    /**
     * About ninety machines at the sixty hospitals (one or two each): our products and other (fictitious) makes, installed between six months and eleven years
     * ago, with warranties, AMC / CMC contracts (some ending within the next two months) and a few not working. Recorded by each branch's BDE through
     * InstalledBaseService.
     *
     * @param  array<string, Location>  $locations
     * @param  array<string, array{government: list<Ledger>, private: list<Ledger>}>  $hospitals
     * @return array<string, list<InstalledMachine>> branch code => its machines
     */
    private function installedBase(array $locations, array $hospitals): array
    {
        $service = app(InstalledBaseService::class);
        $catalogue = collect(self::catalogue())->keyBy(fn (array $product) => $product[0]);
        $ours = ['MSH-OT-001', 'MSH-OT-002', 'MSH-OT-003', 'MSH-OT-004', 'MSH-OT-006', 'MSH-CC-001', 'MSH-CC-002', 'MSH-CC-003', 'MSH-CC-004', 'MSH-CC-006', 'MSH-CC-007',
            'MSH-IMG-001', 'MSH-IMG-002', 'MSH-IMG-003', 'MSH-END-001', 'MSH-END-003', 'MSH-STR-001', 'MSH-STR-002', 'MSH-SUR-004'];
        $others = [
            ['Patient monitor', 'Cardiotek', 'CT-800', '65000'], ['Anaesthesia machine', 'Medivolt', 'Aeros 5', '720000'], ['Mobile C-arm', 'Sonora Imaging', 'SC-9', '1650000'],
            ['Steam autoclave', 'Steritron', 'ST-200', '380000'], ['OT table (manual)', 'Vitalis Medical', 'VT-H1', ''], ['Defibrillator', 'Cardiotek', 'Shock 2', '140000'],
            ['Ultrasound scanner', 'Sonora Imaging', 'Echo 4', '1100000'], ['ICU ventilator', 'Medivolt', 'Respi 7', '850000'],
        ];
        $departments = ['OT 1', 'OT 2', 'Cardiac ICU', 'Medical ICU', 'Radiology', 'CSSD', 'Emergency', 'Labour room'];
        $out = [];
        $n = 0;

        foreach (self::BRANCHES as [$code]) {
            $owner = $this->bdeFor($code);
            $customers = [...$hospitals[$code]['government'], ...$hospitals[$code]['private']];

            foreach ($customers as $h => $customer) {
                for ($k = 0; $k < 1 + $h % 2; $k++) {
                    $n++;
                    $installed = $this->today->subMonths(6 + ($n * 7) % 130)->startOfMonth();
                    $warranty = $installed->addMonths($n % 4 === 0 ? 36 : 24)->subDay();
                    $kind = ['cmc', 'amc', 'none'][$n % 3];
                    $cover = $this->today->addDays(($n * 13) % 420 - 40);
                    $cover = $cover->lessThan($warranty) ? $warranty->addYear() : $cover;
                    $mine = $n % 3 !== 2;

                    if ($mine) {
                        $product = $catalogue[$ours[$n % count($ours)]];
                        $item = Item::query()->where('code', $product[0])->firstOrFail();
                        $fields = ['item_id' => (string) $item->id, 'description' => '', 'make' => ucfirst(strtolower($product[8])), 'model' => $product[0],
                            'supplied_by_us' => true, 'purchase_value' => bcdiv(bcmul($product[7], (string) (85 + $n % 10), 2), '100', 0)];
                    } else {
                        [$what, $make, $model, $value] = $others[$n % count($others)];
                        $fields = ['item_id' => '', 'description' => $what, 'make' => $make, 'model' => $model, 'supplied_by_us' => false, 'purchase_value' => $n % 5 === 0 ? '' : $value];
                    }

                    $machine = $service->save(null, $fields + [
                        'location_id' => (string) $locations[$code]->id, 'customer_ledger_id' => (string) $customer->id, 'serial_no' => sprintf('%s-%05d', $mine ? 'MS' : strtoupper(substr($fields['make'], 0, 2)), 10000 + $n * 37),
                        'department' => $departments[$n % count($departments)], 'installed_on' => $installed->toDateString(), 'warranty_until' => $warranty->toDateString(),
                        'cover_kind' => $kind, 'cover_until' => $kind === 'none' ? '' : $cover->toDateString(), 'remarks' => '',
                    ], $owner);

                    if ($n % 11 === 0) {
                        $machine = $service->setState($machine, 'not_working', 'Breakdown reported by the biomedical engineer', null, $owner);
                    }

                    $out[$code][] = $machine;
                }
            }
        }

        return $out;
    }

    /**
     * Forty upgrade offers, four a branch, in every state: a draft, one waiting for approval, an approved one not yet sent, sent ones, accepted ones (an enquiry
     * made from some, old machines collected from some), declined, expired and cancelled. Each offers the same (newer) product — or one of ours for another
     * make — against a buyback of the old machine valued from its age and condition; a few at a higher value with a reason.
     *
     * @param  array<string, Location>  $locations
     * @param  array<string, list<InstalledMachine>>  $machines
     */
    private function upgradeOffers(array $locations, array $machines): void
    {
        $service = app(UpgradeOfferService::class);
        $approvals = app(ApprovalService::class);
        $manager = $this->user('manager');
        $accounts = $this->user('accounts');
        $plan = ['draft', 'pending', 'sent', 'collected', 'accepted', 'declined', 'expired', 'cancelled', 'approved', 'sent'];
        $found = ['draft' => 2, 'pending' => 3, 'approved' => 4, 'sent' => 9, 'accepted' => 15, 'collected' => 25, 'declined' => 20, 'expired' => 60, 'cancelled' => 12];
        $replacements = ['MSH-CC-001', 'MSH-OT-004', 'MSH-IMG-001', 'MSH-STR-001', 'MSH-OT-001', 'MSH-CC-003', 'MSH-IMG-002', 'MSH-CC-002'];
        $n = 0;

        $approve = function (UpgradeOffer $offer, User $maker) use ($approvals, $manager, $accounts) {
            $approvals->submit($offer->fresh(), $maker);
            $approvals->approve($offer->fresh(), $manager, 'Buyback value checked against the machine’s age');

            if ($offer->fresh()->isPendingApproval()) {
                $approvals->approve($offer->fresh(), $accounts, 'Buyback within the budget for exchange offers');
            }
        };

        foreach (self::BRANCHES as $b => [$code]) {
            $owner = $this->bdeFor($code);
            $candidates = collect($machines[$code] ?? [])->filter(fn (InstalledMachine $m) => $m->fresh()?->inService())->values();

            for ($i = 0; $i < 4 && $i < $candidates->count(); $i++) {
                $n++;
                $stage = $plan[($b * 4 + $i) % count($plan)];
                $machine = $candidates[($i * 2) % $candidates->count()];
                $product = $machine->item_id !== null ? Item::query()->find($machine->item_id) : Item::query()->where('code', $replacements[$n % count($replacements)])->first();

                if ($product === null || $product->approval_status->value !== 'approved') {
                    continue;
                }

                $condition = ['b', 'c', 'a', 'd', 'b', 'dead'][$n % 6];
                $above = $machine->purchase_value === null || $n % 7 === 0;   // nothing to value it from, or a sweetener: a value with a reason
                $start = $this->today->subDays($found[$stage] + $n % 3)->setTime(11, 0);
                $input = [
                    'location_id' => (string) $locations[$code]->id, 'customer_ledger_id' => (string) $machine->customer_ledger_id, 'owner_id' => (string) $owner->id,
                    'offer_date' => $start->toDateString(), 'valid_until' => $start->addDays(30)->toDateString(), 'place_of_supply' => '',
                    'terms' => "Prices are before GST, which is charged as shown.\nThe buyback value is adjusted against your payment; the new machine is invoiced at its full price.\nThe old machine is collected by us when the new one is installed.",
                    'items' => [['item_id' => (string) $product->id, 'unit_id' => (string) $product->base_unit_id, 'quantity' => '1', 'rate' => '', 'rate_reason' => '']],
                    'buybacks' => $n % 9 === 4 ? [] : [[
                        'installed_machine_id' => (string) $machine->id, 'condition' => $condition,
                        'buyback_value' => $above ? (string) min(25000 + ($n % 6) * 15000, (int) bcmul((string) ($product->standard_cost ?? '100000'), '0.3', 0)) : '',   // never more than the new machine
                        'value_reason' => $above ? 'Matches the exchange value a competitor offered in writing' : '',
                    ]],
                ];

                $offer = $this->at($start, fn () => $service->create($input, $owner));

                if ($stage === 'draft') {
                    continue;
                }

                if ($stage === 'pending') {
                    $this->at($start->addHours(2), fn () => $approvals->submit($offer->fresh(), $owner));

                    continue;
                }

                $this->at($start->addDay(), fn () => $approve($offer, $owner));

                if ($stage === 'approved') {
                    continue;
                }

                if ($stage === 'cancelled') {
                    $this->at($start->addDays(2), fn () => $service->cancel($offer->fresh(), 'The hospital postponed its budget to the next financial year', $owner));

                    continue;
                }

                $this->at($start->addDays(2), fn () => $service->send($offer->fresh(), $owner));

                if ($stage === 'sent') {
                    continue;
                }

                if ($stage === 'expired') {
                    $this->at($start->addDays(31)->setTime(0, 40), fn () => $service->expireDue(now()));

                    continue;
                }

                if ($stage === 'declined') {
                    $this->at($start->addDays(7), fn () => $service->decline($offer->fresh(), 'Chose to extend the CMC on the old machine for one more year', $owner));

                    continue;
                }

                $this->at($start->addDays(6), fn () => $service->accept($offer->fresh(), 'Purchase committee approved the exchange', $owner));

                if ($n % 2 === 0) {
                    $this->at($start->addDays(6)->addMinutes(5), fn () => $service->makeEnquiry($offer->fresh(), $owner));
                }

                if ($stage === 'collected') {
                    foreach ($offer->fresh()->buybacks as $line) {
                        $this->at($start->addDays(13), fn () => $service->collect($offer->fresh(), $line->id, now()->toDateString(), 'Collected with the installation van', $owner));
                    }
                }
            }
        }
    }

    /** The EMD comes back on `$on`, if that day has come and there was money out. */
    private function refund(TenderService $service, Tender $tender, User $accounts, CarbonImmutable $on): void
    {
        if ($on->greaterThan($this->today) || $tender->fresh()->emd_state !== 'paid') {
            return;
        }

        $this->at($on->setTime(12, 0), fn () => $service->recordEmd($tender->fresh(), 'refunded', ['on' => now()->toDateString(), 'note' => 'Received back by NEFT'], $accounts));
    }

    // ---- helpers -------------------------------------------------------------------------------------------------------

    private function user(string $who): User
    {
        return User::query()->where('email', "{$who}@zenvanta.test")->firstOrFail();
    }

    private function bdeFor(string $branch): User
    {
        return $this->user(match ($branch) {
            'DEL', 'LKO', 'JAI' => 'bde.north',
            'BLR', 'CHE', 'HYD' => 'bde.south',
            'KOL', 'PAT' => 'bde.east',
            default => 'bde.west',
        });
    }

    private function gstin(string $stateCode, string $pan): string
    {
        $first14 = $stateCode.$pan.'1Z';

        return $first14.Gstin::checkCharacter($first14);
    }

    /** A fictitious ten-digit mobile number. */
    private function mobile(int $n): string
    {
        return '9'.sprintf('%09d', 712000000 + $n * 7919);
    }

    /** @return list<array<string, mixed>> */
    private function address(string $stateCode, string $line, string $city, string $pin): array
    {
        return [[
            'id' => '', 'label' => 'Head office', 'is_billing' => true, 'is_shipping' => true, 'is_default_billing' => true, 'is_default_shipping' => true,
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
        // GST is registered per state: a branch outside the company GSTIN's state has a registration of its own (same PAN, fictitious)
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

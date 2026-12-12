<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        // Needed everywhere: permissions and the standard roles.
        $this->call(RolePermissionSeeder::class);

        // System data shared by every company (the 15 industry templates), also in production.
        $this->call(IndustryTemplateSeeder::class);

        // Demo companies and one user per role, with a known password: development only.
        if (! app()->isProduction()) {
            $this->call(DemoCompanySeeder::class);
            $this->call(HealthcareDemoSeeder::class);   // the healthcare dealer (HC1): ten branches, hospitals, surgical products, tenders
            $this->call(ConstructionDemoSeeder::class);   // a construction contractor: five project sites, procurement → billing, work packages, books
            $this->call(ElectronicsDemoSeeder::class);    // an electronics manufacturer: factory + 4 sales branches, the whole cycle from enquiry to books
            $this->call(OwnerAccessSeeder::class);        // the owner's logins (Super Admin, Company Admin, Management) switch between every company
        }
    }
}

<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * One owner over every company: the main demo's owner logins (Super Admin, the company administrator and Management) are members of every active company
 * with all its branches, so they move between companies with the company switcher instead of signing in again. Run after the demo companies; running it again
 * changes nothing that is already in place. Each company's own logins stay in their own company.
 */
class OwnerAccessSeeder extends Seeder
{
    public const OWNERS = ['admin@zenvanta.test', 'companyadmin@zenvanta.test', 'management@zenvanta.test'];

    public function run(): void
    {
        $owners = DB::table('users')->whereIn('email', self::OWNERS)->pluck('id', 'email');
        $companies = DB::table('companies')->whereNull('deleted_at')->where('status', 'active')->orderBy('id')->pluck('code', 'id');

        foreach ($companies as $companyId => $code) {
            foreach ($owners as $email => $userId) {
                $membership = DB::table('company_user')->where('company_id', $companyId)->where('user_id', $userId);

                if (! $membership->exists()) {
                    DB::table('company_user')->insert(['company_id' => $companyId, 'user_id' => $userId, 'all_locations' => true, 'created_at' => now(), 'updated_at' => now()]);
                    $this->command->info("{$email} added to {$code}");
                } elseif ($membership->clone()->where('all_locations', false)->update(['all_locations' => true, 'updated_at' => now()]) > 0) {
                    $this->command->info("{$email} now sees every branch of {$code}");
                }
            }
        }
    }
}

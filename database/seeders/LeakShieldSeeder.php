<?php

namespace Database\Seeders;

use App\Models\Department;
use App\Models\LeakShield\AlertRecipient;
use App\Models\Role;
use App\Models\User;
use App\Services\LeakShield\DemoAccounts;
use App\Services\LeakShield\LeakShieldDefaults;
use App\Services\LeakShield\LeakShieldSamples;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

/**
 * LeakShield demo data: the Data Protection Officer and Security Analyst accounts, the four demo approved folders
 * and their alert recipients. Synthetic test files are written by `php artisan leakshield:samples` (Python + Faker).
 *
 *   php artisan db:seed --class=LeakShieldSeeder
 */
class LeakShieldSeeder extends Seeder
{
    public function run(): void
    {
        LeakShieldDefaults::install();

        $oca = Department::where('code', 'OCA')->first() ?? Department::first();
        $ict = Department::where('code', 'ICT')->first() ?? $oca;

        $accounts = [
            ['first_name' => 'Patricia', 'last_name' => 'Villareal', 'email' => 'dpo@mati.com', 'role' => 'Data Protection Officer', 'department' => $oca],
            ['first_name' => 'Marco', 'last_name' => 'Bautista', 'email' => 'analyst@mati.com', 'role' => 'Security Analyst', 'department' => $ict],
        ];

        foreach ($accounts as $account) {
            $role = Role::where('role_name', $account['role'])->first();
            $user = User::firstOrCreate(
                ['email' => $account['email']],
                [
                    'first_name'    => $account['first_name'],
                    'last_name'     => $account['last_name'],
                    'password'      => Hash::make('password123'),
                    'role_id'       => $role?->role_id,
                    'department_id' => $account['department']?->department_id,
                    'is_active'     => true,
                ]
            );

            // The DPO gets every High alert by email; the analysts follow the dashboard
            if ($account['role'] === 'Data Protection Officer') {
                AlertRecipient::firstOrCreate(
                    ['email' => $user->email],
                    ['name' => $user->name . ' (DPO)', 'min_severity' => 'high', 'is_active' => true]
                );
            }
        }

        AlertRecipient::firstOrCreate(
            ['email' => 'ict-security@mati.com'],
            ['name' => 'ICT Security Desk', 'min_severity' => 'medium', 'is_active' => true]
        );

        app(LeakShieldSamples::class)->ensureFolders(User::where('email', 'admin@mati.com')->first());

        // Listed on the login page until each password is changed
        DemoAccounts::record();
    }
}

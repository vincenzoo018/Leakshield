<?php

namespace App\Services\LeakShield;

use App\Models\LeakShield\Setting;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Throwable;

/**
 * Demo accounts seeded for testing, listed on the login page until their passwords are changed (PDF: Required Data 1).
 *
 * When the seeder runs, each account that still has the demo password is recorded by a fingerprint of its password
 * hash (SHA-256 of the hash, never the password). The login page lists an account only while its hash is unchanged,
 * so changing the password (My Profile) removes it at once. Never shown when APP_ENV=production.
 */
class DemoAccounts
{
    public const PASSWORD = 'password123';

    /** email => how the login page names the account */
    public const ACCOUNTS = [
        'admin@mati.com'   => 'Administrator',
        'dpo@mati.com'     => 'Data Protection Officer',
        'analyst@mati.com' => 'Security Analyst',
    ];

    /** Records the demo accounts that still use the demo password (run by LeakShieldSeeder) */
    public static function record(): int
    {
        $recorded = [];
        foreach (User::whereIn('email', array_keys(self::ACCOUNTS))->get() as $user) {
            if (Hash::check(self::PASSWORD, (string) $user->password)) {
                $recorded[] = ['user_id' => $user->id, 'fingerprint' => self::fingerprint($user)];
            }
        }
        Setting::put('demo_accounts', json_encode($recorded));

        return count($recorded);
    }

    /** @return array<int, array{label: string, email: string, password: string}> */
    public static function forLoginPage(): array
    {
        if (app()->environment('production') || !config('leakshield.demo_accounts_on_login', true)) {
            return [];
        }

        try {
            $out = [];
            foreach (self::stillDemo() as $user) {
                $out[] = ['label' => self::ACCOUNTS[$user->email] ?? ($user->role?->role_name ?? 'Account'), 'email' => $user->email, 'password' => self::PASSWORD];
            }

            return $out;
        } catch (Throwable) {
            // Before migrations ran, or the metadata database is unavailable: the login page must still work
            return [];
        }
    }

    /** @return array<int, bool> user id => still on the demo password */
    public static function status(): array
    {
        try {
            return self::stillDemo()->mapWithKeys(fn (User $u) => [$u->id => true])->all();
        } catch (Throwable) {
            return [];
        }
    }

    /** @return \Illuminate\Support\Collection<int, User> active demo accounts whose password hash is unchanged */
    private static function stillDemo()
    {
        $recorded = collect(json_decode((string) Setting::get('demo_accounts'), true) ?: []);
        if ($recorded->isEmpty()) {
            return collect();
        }
        $fingerprints = $recorded->pluck('fingerprint', 'user_id');

        return User::with('role')->whereIn('id', $fingerprints->keys())->where('is_active', true)->get()
            ->filter(fn (User $u) => hash_equals((string) $fingerprints[$u->id], self::fingerprint($u)))
            ->sortBy(fn (User $u) => array_search($u->email, array_keys(self::ACCOUNTS), true))
            ->values();
    }

    private static function fingerprint(User $user): string
    {
        return hash('sha256', (string) $user->getAuthPassword());
    }
}

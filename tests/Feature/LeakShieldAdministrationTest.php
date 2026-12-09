<?php

namespace Tests\Feature;

use App\Contracts\LeakShield\DetectionEngine;
use App\Models\Department;
use App\Models\LeakShield\Alert;
use App\Models\LeakShield\AuditLog;
use App\Models\LeakShield\Folder;
use App\Models\Role;
use App\Models\User;
use App\Services\LeakShield\DemoAccounts;
use App\Support\LeakShield\LeakShieldDb;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Inertia\Testing\AssertableInertia;
use Tests\Support\FakeDetectionEngine;
use Tests\TestCase;

/**
 * LeakShield administration: demo accounts on the login page (until their passwords change), profile access for the
 * LeakShield roles, and where the metadata is kept (TrackNGo's database; accounts stay there on any other connection).
 */
class LeakShieldAdministrationTest extends TestCase
{
    use RefreshDatabase;

    private string $root;
    private Department $office;
    private User $admin;
    private User $dpo;
    private User $analyst;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        $this->root = storage_path('framework/testing/leakshield-admin-' . uniqid());
        File::ensureDirectoryExists($this->root . '/intake');
        config([
            'leakshield.allowed_roots' => [$this->root],
            'leakshield.sample_root'   => $this->root,
        ]);

        $this->office = Department::create(['department_name' => 'Office of the City Administrator', 'code' => 'OCA', 'is_active' => true]);
        $this->admin = $this->makeUser('Admin', 'Admin', 'admin@mati.com', 'password123');
        $this->dpo = $this->makeUser('Dana', 'Data Protection Officer', 'dpo@mati.com', 'password123');
        $this->analyst = $this->makeUser('Andy', 'Security Analyst', 'analyst@mati.com', 'password123');

        $this->app->instance(DetectionEngine::class, new FakeDetectionEngine);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->root);
        parent::tearDown();
    }

    private function makeUser(string $firstName, string $roleName, string $email, string $password = 'password'): User
    {
        $role = Role::firstOrCreate(['role_name' => $roleName], ['position' => $roleName]);

        return User::forceCreate([
            'first_name'    => $firstName,
            'last_name'     => 'Tester',
            'email'         => $email,
            'password'      => Hash::make($password),
            'role_id'       => $role->role_id,
            'department_id' => $this->office->department_id,
            'is_active'     => true,
        ]);
    }

    private function folder(): Folder
    {
        return Folder::create([
            'name' => 'Intake', 'path' => realpath($this->root . '/intake'), 'kind' => 'internal',
            'allowed_extensions' => ['txt', 'csv'], 'recursive' => true, 'schedule' => 'manual', 'is_active' => true,
        ]);
    }

    // ── Demo accounts on the login page ────────────────────────────────────────────────────────────────────────

    public function test_demo_accounts_show_on_the_login_page_until_their_passwords_change(): void
    {
        $this->assertSame(3, DemoAccounts::record());
        $this->get('/login')->assertInertia(fn (AssertableInertia $page) => $page->component('auth/login')
            ->has('demoAccounts', 3)->where('demoAccounts.0.email', 'admin@mati.com')->where('demoAccounts.1.label', 'Data Protection Officer'));

        // The analyst changes their password (My Profile): gone from the login page, and audited in LeakShield
        $this->actingAs($this->analyst)->put('/profile/password', [
            'current_password' => 'password123', 'password' => 'N3w-Strong-Passphrase!', 'password_confirmation' => 'N3w-Strong-Passphrase!',
        ])->assertSessionHasNoErrors();
        $this->assertTrue(AuditLog::where('event', 'password_changed')->where('user_id', $this->analyst->id)->exists());

        auth()->logout();
        $this->get('/login')->assertInertia(fn (AssertableInertia $page) => $page->has('demoAccounts', 2)
            ->where('demoAccounts', fn ($accounts) => !collect($accounts)->contains('email', 'analyst@mati.com')));

        // Never in production
        $this->app['env'] = 'production';
        $this->assertSame([], DemoAccounts::forLoginPage());
    }

    public function test_leakshield_accounts_can_open_their_profile(): void
    {
        $this->actingAs($this->dpo)->get('/profile')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page->component('profile/Show'));
    }

    // ── Where the metadata is kept ─────────────────────────────────────────────────────────────────────────────

    public function test_leakshield_uses_trackngos_own_database_unless_told_otherwise(): void
    {
        // Production / local default: no LEAKSHIELD_DB_CONNECTION, so the TrackNGo database (MySQL in this project)
        config(['leakshield.database.connection' => null, 'database.default' => 'mysql']);
        $this->assertSame('mysql', LeakShieldDb::connection());
        $this->assertSame('mysql', LeakShieldDb::driver());
        $this->assertStringStartsWith('MySQL database', LeakShieldDb::describe());
        $this->assertSame('mysql.leakshield_alerts', LeakShieldDb::table('leakshield_alerts'));

        // LEAKSHIELD_DB_CONNECTION picks another connection (the tests use the test database this way)
        config(['leakshield.database.connection' => 'sqlite']);
        $this->assertSame('sqlite', LeakShieldDb::connection());

        config(['leakshield.database.connection' => 'sqlite', 'database.default' => 'sqlite']);
    }

    public function test_users_live_in_trackngos_database_when_leakshield_uses_another_connection(): void
    {
        File::put($this->root . '/intake/list.csv', "Name,Mobile,Email\n" . implode("\n", array_map(fn ($i) => "P{$i},0917-555-" . str_pad((string) $i, 4, '0', STR_PAD_LEFT) . ",p{$i}@example.com", range(1, 10))) . "\n");

        // LeakShield's tables on another connection; accounts stay in the TrackNGo (test) database
        $file = $this->root . '/leakshield.sqlite';
        touch($file);
        config([
            'database.connections.leakshield_elsewhere' => ['driver' => 'sqlite', 'database' => $file, 'prefix' => '', 'foreign_key_constraints' => false],
            'leakshield.database.connection'            => 'leakshield_elsewhere',
        ]);

        try {
            \App\Support\LeakShield\LeakShieldSchema::create('leakshield_elsewhere');
            \App\Services\LeakShield\LeakShieldDefaults::install();
            $this->actingAs($this->analyst)->post('/leakshield/scans', ['folder_ids' => [$this->folder()->id]])->assertSessionHas('success');

            $alert = Alert::where('policy_name', 'Bulk personal records')->firstOrFail();
            $this->actingAs($this->analyst)->post("/leakshield/alerts/{$alert->id}/review", ['status' => 'valid', 'note' => 'Confirmed'])->assertSessionHasNoErrors();
            $this->actingAs($this->dpo)->get("/leakshield/alerts/{$alert->id}")->assertOk()
                ->assertInertia(fn (AssertableInertia $page) => $page->where('alert.reviewer', 'Andy Tester'));
        } finally {
            DB::purge('leakshield_elsewhere');
            config(['leakshield.database.connection' => 'sqlite']);
        }
    }
}

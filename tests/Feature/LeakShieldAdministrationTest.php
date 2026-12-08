<?php

namespace Tests\Feature;

use App\Contracts\LeakShield\DetectionEngine;
use App\Models\Department;
use App\Models\LeakShield\Alert;
use App\Models\LeakShield\AuditLog;
use App\Models\LeakShield\Detector;
use App\Models\LeakShield\Folder;
use App\Models\LeakShield\Policy;
use App\Models\LeakShield\Scan;
use App\Models\Role;
use App\Models\User;
use App\Services\LeakShield\DemoAccounts;
use App\Services\LeakShield\LeakShieldDatabase;
use App\Support\LeakShield\LeakShieldDb;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Inertia\Testing\AssertableInertia;
use Tests\Support\FakeDetectionEngine;
use Tests\TestCase;

/**
 * LeakShield administration: custom detection rules, demo accounts on the login page, user accounts and roles,
 * the SQLite metadata database (move, backups) and the saved report exports, live updates and profile access.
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
            'leakshield.allowed_roots'         => [$this->root],
            'leakshield.sample_root'           => $this->root,
            'leakshield.database.backup_path'  => $this->root . '/backups',
            'leakshield.database.export_path'  => $this->root . '/reports',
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

    private function customRule(array $overrides = []): array
    {
        return $overrides + [
            'entity_type' => 'employee_number', 'label' => 'Employee number', 'description' => 'HR employee numbers',
            'category' => 'identifier', 'pattern' => '\bEMP-\d{4}\b', 'base_score' => 0.7, 'min_score' => 0.5,
            'mask_style' => 'full', 'context_words' => ['employee'], 'is_enabled' => true,
        ];
    }

    // ── Custom detection rules ─────────────────────────────────────────────────────────────────────────────────

    public function test_the_dpo_adds_a_custom_pattern_rule_that_scans_use_and_policies_can_alert_on(): void
    {
        $this->actingAs($this->analyst)->post('/leakshield/rules', $this->customRule())->assertForbidden();
        $this->actingAs($this->dpo)->post('/leakshield/rules', $this->customRule(['pattern' => '([unclosed']))->assertSessionHasErrors('pattern');
        $this->actingAs($this->dpo)->post('/leakshield/rules', $this->customRule(['entity_type' => 'ph_tin']))->assertSessionHasErrors('entity_type');
        $this->actingAs($this->dpo)->post('/leakshield/rules', $this->customRule())->assertSessionHasNoErrors();

        $rule = Detector::where('entity_type', 'EMPLOYEE_NUMBER')->firstOrFail();
        $this->assertTrue($rule->is_custom);
        $this->assertTrue(AuditLog::where('event', 'detector_created')->where('rule', 'EMPLOYEE_NUMBER')->exists());

        // A policy on the new data type, approved by the DPO
        $this->actingAs($this->dpo)->post('/leakshield/policies', [
            'name' => 'Employee numbers', 'match_type' => 'entity_count', 'entity_types' => ['EMPLOYEE_NUMBER'],
            'threshold' => 2, 'severity' => 'medium', 'is_enabled' => true,
        ])->assertSessionHasNoErrors();
        $policy = Policy::where('name', 'Employee numbers')->firstOrFail();
        $this->actingAs($this->dpo)->post("/leakshield/policies/{$policy->id}/approve");

        File::put($this->root . '/intake/staff.txt', "Employee EMP-1042\nEmployee EMP-2210\n");
        $engine = new FakeDetectionEngine;
        $this->app->instance(DetectionEngine::class, $engine);
        $this->actingAs($this->analyst)->post('/leakshield/scans', ['folder_ids' => [$this->folder()->id]]);

        $this->assertSame('EMPLOYEE_NUMBER', $engine->lastCustom[0]['entity']);
        $this->assertSame('full', $engine->lastCustom[0]['mask']);
        $this->assertArrayNotHasKey('EMPLOYEE_NUMBER', $engine->lastContext); // custom context travels with the rule
        $this->assertTrue(Alert::where('policy_name', 'Employee numbers')->where('match_count', 2)->exists());

        // In use by a policy: cannot be deleted
        $this->actingAs($this->dpo)->delete("/leakshield/rules/{$rule->id}")->assertSessionHas('error');
        $this->assertTrue(Detector::whereKey($rule->id)->exists());
        // Built-in rules are switched off, never deleted
        $builtIn = Detector::where('entity_type', 'PH_TIN')->first();
        $this->actingAs($this->dpo)->delete("/leakshield/rules/{$builtIn->id}")->assertSessionHas('error');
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

    // ── Users and roles ────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_administrator_manages_dpo_and_analyst_accounts(): void
    {
        $analystRole = Role::where('role_name', 'Security Analyst')->first();
        $dpoRole = Role::where('role_name', 'Data Protection Officer')->first();
        $mayorRole = Role::firstOrCreate(['role_name' => 'Mayor'], ['position' => 'Mayor']);

        $this->actingAs($this->dpo)->get('/leakshield/users')->assertForbidden();
        $this->actingAs($this->admin)->get('/leakshield/users')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('leakshield/users/Index')->has('users', 3));

        $account = [
            'first_name' => 'Lara', 'last_name' => 'Cruz', 'email' => 'lara.cruz@example.test', 'mobile_number' => '09185830417',
            'department_id' => $this->office->department_id, 'password' => 'Analyst-Pass-2026', 'password_confirmation' => 'Analyst-Pass-2026',
        ];
        // Only the LeakShield roles can be given here
        $this->actingAs($this->admin)->post('/leakshield/users', $account + ['role_id' => $mayorRole->role_id])->assertSessionHasErrors('role_id');
        $this->actingAs($this->admin)->post('/leakshield/users', $account + ['role_id' => $analystRole->role_id])->assertSessionHasNoErrors();

        $lara = User::where('email', 'lara.cruz@example.test')->firstOrFail();
        $this->assertTrue($lara->hasRole('Security Analyst'));
        $this->assertTrue(AuditLog::where('event', 'user_created')->exists());

        $this->actingAs($this->admin)->put("/leakshield/users/{$lara->id}/role", ['role_id' => $dpoRole->role_id])->assertSessionHasNoErrors();
        $this->assertTrue($lara->refresh()->hasRole('Data Protection Officer'));

        $this->actingAs($this->admin)->post("/leakshield/users/{$lara->id}/toggle")->assertSessionHasNoErrors();
        $this->assertFalse((bool) $lara->refresh()->is_active);

        $this->actingAs($this->admin)->put("/leakshield/users/{$lara->id}/password", ['password' => 'Another-Pass-2026', 'password_confirmation' => 'Another-Pass-2026'])
            ->assertSessionHasNoErrors();
        $this->assertTrue(Hash::check('Another-Pass-2026', $lara->refresh()->password));

        // Administrator accounts are managed in TrackNGo's User Accounts, not here
        $this->actingAs($this->admin)->post("/leakshield/users/{$this->admin->id}/toggle")->assertSessionHasErrors('user');
        $this->assertTrue((bool) $this->admin->refresh()->is_active);
    }

    // ── Metadata database, backups and saved exports ───────────────────────────────────────────────────────────

    public function test_backups_and_report_exports_are_saved_and_only_the_right_roles_download_them(): void
    {
        File::put($this->root . '/intake/list.csv', "Name,Mobile\nA,0917-555-0001\n");
        $this->actingAs($this->analyst)->post('/leakshield/scans', ['folder_ids' => [$this->folder()->id]]);

        $this->actingAs($this->admin)->post('/leakshield/settings/backup')->assertSessionHas('success');
        $backups = app(LeakShieldDatabase::class)->status()['backups'];
        $this->assertCount(1, $backups);
        $this->assertTrue(AuditLog::where('event', 'backup_created')->exists());

        // On TrackNGo's database the backup is a JSON copy of every leakshield_* table, with masked values only
        $this->assertStringEndsWith('.json', $backups[0]['name']);
        $backup = json_decode((string) file_get_contents($this->root . '/backups/' . $backups[0]['name']), true);
        $this->assertCount(1, $backup['tables']['leakshield_scans']);
        $this->assertSame('09XX-XXX-0001', $backup['tables']['leakshield_findings'][0]['masked_value']);
        $this->assertStringNotContainsString('0917-555-0001', (string) file_get_contents($this->root . '/backups/' . $backups[0]['name']));

        $this->actingAs($this->admin)->get('/leakshield/settings/backups/' . $backups[0]['name'])->assertOk();
        $this->actingAs($this->dpo)->get('/leakshield/settings/backups/' . $backups[0]['name'])->assertForbidden();
        $this->actingAs($this->admin)->get('/leakshield/settings/backups/..%2F..%2F.env')->assertNotFound();

        $this->artisan('leakshield:export-reports')->assertSuccessful();
        $exports = app(LeakShieldDatabase::class)->exports();
        $this->assertCount(2, $exports);
        $this->actingAs($this->dpo)->get('/leakshield/reports/archive/' . $exports[0]['name'])->assertOk();
        $this->actingAs($this->admin)->get('/leakshield/reports/archive/' . $exports[0]['name'])->assertForbidden();
        $this->assertStringNotContainsString('0917-555-0001', (string) file_get_contents($this->root . '/reports/' . $exports[0]['name']));

        // Scheduled runs respect the settings
        \App\Models\LeakShield\Setting::put('backups_enabled', false);
        $this->artisan('leakshield:backup --scheduled')->expectsOutputToContain('turned off')->assertSuccessful();
    }

    public function test_leakshield_uses_trackngos_own_database_unless_told_otherwise(): void
    {
        // Production / local default: no LEAKSHIELD_DB_CONNECTION, so the TrackNGo database (MySQL in this project)
        config(['leakshield.database.connection' => null, 'database.default' => 'mysql']);
        $this->assertSame('mysql', LeakShieldDb::connection());
        $this->assertFalse(LeakShieldDb::usesSqliteFile());
        $this->assertStringStartsWith('MySQL database', LeakShieldDb::describe());

        // The separate SQLite file is only ever used when chosen explicitly
        config(['leakshield.database.connection' => LeakShieldDb::SQLITE]);
        $this->assertTrue(LeakShieldDb::usesSqliteFile());

        config(['leakshield.database.connection' => 'sqlite', 'database.default' => 'sqlite']);
    }

    public function test_users_live_in_trackngos_database_when_leakshield_uses_another_connection(): void
    {
        File::put($this->root . '/intake/list.csv', "Name,Mobile,Email\n" . implode("\n", array_map(fn ($i) => "P{$i},0917-555-" . str_pad((string) $i, 4, '0', STR_PAD_LEFT) . ",p{$i}@example.com", range(1, 10))) . "\n");

        // LeakShield's tables on a separate SQLite file; accounts stay in the TrackNGo (test) database
        $file = $this->root . '/leakshield.sqlite';
        touch($file);
        config(['leakshield.database.connection' => LeakShieldDb::SQLITE, 'database.connections.leakshield.database' => $file]);
        LeakShieldDb::forget();

        try {
            \App\Support\LeakShield\LeakShieldSchema::create(LeakShieldDb::SQLITE);
            \App\Services\LeakShield\LeakShieldDefaults::install();
            $this->actingAs($this->analyst)->post('/leakshield/scans', ['folder_ids' => [$this->folder()->id]])->assertSessionHas('success');

            $alert = Alert::where('policy_name', 'Bulk personal records')->firstOrFail();
            $this->actingAs($this->analyst)->post("/leakshield/alerts/{$alert->id}/review", ['status' => 'valid', 'note' => 'Confirmed'])->assertSessionHasNoErrors();
            $this->actingAs($this->dpo)->get("/leakshield/alerts/{$alert->id}")->assertOk()
                ->assertInertia(fn (AssertableInertia $page) => $page->where('alert.reviewer', 'Andy Tester'));
        } finally {
            DB::purge(LeakShieldDb::SQLITE);
            config(['leakshield.database.connection' => 'sqlite']);
        }
    }

    // ── Live updates ───────────────────────────────────────────────────────────────────────────────────────────

    public function test_leakshield_pages_get_a_live_update_stamp_and_other_roles_do_not(): void
    {
        $this->actingAs($this->dpo)->getJson('/api/changes')->assertOk()->assertJsonStructure(['stamps' => ['leakshield']]);
        $mayor = $this->makeUser('Mara', 'Mayor', 'mayor@example.test');
        $this->actingAs($mayor)->getJson('/api/changes')->assertOk()->assertJsonMissingPath('stamps.leakshield');
    }
}

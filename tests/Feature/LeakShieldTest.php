<?php

namespace Tests\Feature;

use App\Contracts\LeakShield\DetectionEngine;
use App\Models\Department;
use App\Models\EmailNotification;
use App\Models\LeakShield\Alert;
use App\Models\LeakShield\AlertRecipient;
use App\Models\LeakShield\AuditLog;
use App\Models\LeakShield\Detector;
use App\Models\LeakShield\Finding;
use App\Models\LeakShield\Folder;
use App\Models\LeakShield\Policy;
use App\Models\LeakShield\Scan;
use App\Models\LeakShield\ScanFile;
use App\Models\Role;
use App\Models\SystemNotification;
use App\Models\User;
use App\Services\Document\DocumentWorkflowService;
use App\Services\LeakShield\EngineUnavailable;
use App\Services\LeakShield\LeakShieldDefaults;
use App\Services\LeakShield\PolicyEvaluator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Inertia\Testing\AssertableInertia;
use LogicException;
use Tests\Support\FakeDetectionEngine;
use Tests\TestCase;

/**
 * LeakShield (Data Leak Prevention Monitor): RBAC, scanning approved folders, policy matching, masked findings,
 * alerts and their review, metadata-only audit log, reports. The Presidio engine is replaced by a fake that reads
 * the test files the same way (so renamed copies with the same content behave like the original).
 */
class LeakShieldTest extends TestCase
{
    use RefreshDatabase;

    private string $root;
    private User $admin;
    private User $dpo;
    private User $analyst;
    private User $mayor;
    private Department $office;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        $this->root = storage_path('framework/testing/leakshield-' . uniqid());
        File::ensureDirectoryExists($this->root . '/intake');
        File::ensureDirectoryExists($this->root . '/shared');
        config(['leakshield.allowed_roots' => [$this->root], 'leakshield.sample_root' => $this->root]);

        $this->office = Department::create(['department_name' => 'Office of the City Administrator', 'code' => 'OCA', 'is_active' => true]);
        $this->admin = $this->makeUser('Admin', 'Admin');
        $this->dpo = $this->makeUser('Dana', 'Data Protection Officer');
        $this->analyst = $this->makeUser('Andy', 'Security Analyst');
        $this->mayor = $this->makeUser('Mara', 'Mayor');

        $this->app->instance(DetectionEngine::class, new FakeDetectionEngine);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->root);
        parent::tearDown();
    }

    private function makeUser(string $firstName, string $roleName): User
    {
        $role = Role::firstOrCreate(['role_name' => $roleName], ['position' => $roleName]);

        return User::forceCreate([
            'first_name'    => $firstName,
            'last_name'     => 'Tester',
            'email'         => strtolower($firstName) . '@example.test',
            'password'      => Hash::make('password'),
            'role_id'       => $role->role_id,
            'department_id' => $this->office->department_id,
            'is_active'     => true,
        ]);
    }

    private function folder(string $dir, string $kind = 'internal'): Folder
    {
        return Folder::create([
            'name'               => ucfirst($dir),
            'path'               => realpath($this->root . '/' . $dir),
            'kind'               => $kind,
            'allowed_extensions' => ['txt', 'csv'],
            'recursive'          => true,
            'schedule'           => 'manual',
            'is_active'          => true,
        ]);
    }

    /** A synthetic masterlist: $rows lines each with a mobile number and an email */
    private function masterlist(int $rows): string
    {
        $lines = ['Name,Mobile,Email'];
        for ($i = 1; $i <= $rows; $i++) {
            $lines[] = "Person {$i},0917-555-" . str_pad((string) $i, 4, '0', STR_PAD_LEFT) . ",person{$i}@example.com";
        }

        return implode("\n", $lines) . "\n";
    }

    // ── Setup and RBAC ─────────────────────────────────────────────────────────────────────────────────────────

    public function test_migration_installs_roles_detection_rules_and_approved_default_policies(): void
    {
        $this->assertTrue(Role::where('role_name', 'Data Protection Officer')->exists());
        $this->assertTrue(Role::where('role_name', 'Security Analyst')->exists());
        $this->assertSame(count(LeakShieldDefaults::DETECTORS), Detector::count());
        $this->assertSame(7, Policy::enforced()->count());

        $bulk = Policy::where('name', 'Bulk personal records')->first();
        $this->assertSame('record_count', $bulk->match_type);
        $this->assertSame(10, $bulk->threshold);
        $this->assertSame('high', $bulk->severity);
    }

    public function test_each_role_sees_only_its_part_of_leakshield(): void
    {
        // Administrator: dashboard, folders, recipients, settings, audit log; no scanning, no rule changes
        $this->actingAs($this->admin)->get('/leakshield')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('leakshield/Dashboard')
                ->where('leakshield.can', fn ($can) => $can['folders.manage'] === true && $can['scan'] === false && $can['reports.export'] === false));
        $this->actingAs($this->admin)->get('/leakshield/folders')->assertOk();
        $this->actingAs($this->admin)->get('/leakshield/settings')->assertOk();
        $this->actingAs($this->admin)->get('/leakshield/audit-log')->assertOk();
        $this->actingAs($this->admin)->post('/leakshield/scans', ['folder_ids' => [1]])->assertForbidden();
        $this->actingAs($this->admin)->put('/leakshield/rules/1', ['is_enabled' => true, 'min_score' => 0.5])->assertForbidden();

        // Security Analyst: scans and investigation; no folders, settings, audit log or rule changes
        $this->actingAs($this->analyst)->get('/leakshield/scans')->assertOk();
        $this->actingAs($this->analyst)->get('/leakshield/folders')->assertForbidden();
        $this->actingAs($this->analyst)->get('/leakshield/settings')->assertForbidden();
        $this->actingAs($this->analyst)->get('/leakshield/audit-log')->assertForbidden();
        $this->actingAs($this->analyst)->post('/leakshield/policies/1/approve')->assertForbidden();

        // DPO: rules and policies, audit log; no folders
        $this->actingAs($this->dpo)->get('/leakshield/policies')->assertOk();
        $this->actingAs($this->dpo)->get('/leakshield/audit-log')->assertOk();
        $this->actingAs($this->dpo)->get('/leakshield/folders')->assertForbidden();

        // Other TrackNGo roles have no LeakShield tab
        $this->actingAs($this->mayor)->get('/leakshield')->assertRedirect('/');
    }

    public function test_leakshield_roles_land_on_leakshield_and_never_on_document_pages(): void
    {
        $this->actingAs($this->dpo)->get('/admin')->assertRedirect('/leakshield');
        $this->actingAs($this->analyst)->get('/receiving/documents')->assertRedirect('/leakshield');
        $this->actingAs($this->analyst)->get('/documents/5')->assertRedirect('/leakshield');
        $this->actingAs($this->analyst)->get('/leakshield')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('auth.user.role', 'analyst'));
    }

    public function test_leakshield_accounts_never_become_document_holders(): void
    {
        $ict = Department::create(['department_name' => 'ICT Office', 'code' => 'ICT', 'is_active' => true]);
        $this->analyst->update(['department_id' => $ict->department_id]);

        $this->assertNull(app(DocumentWorkflowService::class)->resolveOfficeHead($ict->department_id));
    }

    // ── Folders ────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_only_folders_inside_the_approved_roots_can_be_registered(): void
    {
        $outside = storage_path('framework/testing');
        $payload = ['name' => 'X', 'kind' => 'internal', 'allowed_extensions' => ['csv'], 'recursive' => true, 'schedule' => 'manual', 'is_active' => true];

        $this->actingAs($this->admin)->post('/leakshield/folders', $payload + ['path' => $outside])->assertSessionHasErrors('path');
        $this->actingAs($this->admin)->post('/leakshield/folders', $payload + ['path' => $this->root . '/../..'])->assertSessionHasErrors('path');
        $this->actingAs($this->admin)->post('/leakshield/folders', $payload + ['path' => 'intake'])->assertSessionHasNoErrors();

        $this->assertSame(realpath($this->root . '/intake'), Folder::first()->path);
        $this->assertTrue(AuditLog::where('event', 'folder_added')->exists());
    }

    // ── Scanning, policies and alerts ──────────────────────────────────────────────────────────────────────────

    public function test_a_scan_masks_findings_raises_policy_alerts_and_logs_metadata_only(): void
    {
        File::put($this->root . '/intake/applicant_masterlist.csv', $this->masterlist(12));
        File::put($this->root . '/intake/memo.txt', "Counter opens at 8:00 AM.\n");
        File::put($this->root . '/intake/notes.pdf', 'not an allowed type');
        $intake = $this->folder('intake');
        AlertRecipient::create(['name' => 'DPO', 'email' => 'dpo@example.org', 'min_severity' => 'high', 'is_active' => true]);

        $this->actingAs($this->analyst)->post('/leakshield/scans', ['folder_ids' => [$intake->id]])->assertRedirect();

        $scan = Scan::firstOrFail();
        $this->assertSame('completed', $scan->status);
        $this->assertSame(2, $scan->files_scanned); // the .pdf is not an allowed type here
        $this->assertSame(1, $scan->files_flagged);

        $masterlist = ScanFile::where('file_name', 'applicant_masterlist.csv')->firstOrFail();
        $this->assertSame(hash_file('sha256', $this->root . '/intake/applicant_masterlist.csv'), $masterlist->sha256);
        $this->assertSame(['EMAIL_ADDRESS' => 12, 'PH_MOBILE' => 12], $masterlist->entity_counts);

        // Bulk personal records (12 >= 10, High) and contact details (24 >= 3, Low); not government IDs
        $alerts = Alert::orderBy('id')->get();
        $this->assertEqualsCanonicalizing(['Bulk personal records', 'Contact details exposure'], $alerts->pluck('policy_name')->all());
        $bulk = $alerts->firstWhere('policy_name', 'Bulk personal records');
        $this->assertSame('high', $bulk->severity);
        $this->assertSame(12, $bulk->match_count);
        $this->assertSame('open', $bulk->status);

        // Only masked values are stored, never the raw ones
        $this->assertSame(24, Finding::count());
        $this->assertSame(0, Finding::where('masked_value', 'like', '%555-0001%')->count());
        $this->assertTrue(Finding::where('masked_value', '09XX-XXX-0001')->exists());
        foreach (AuditLog::all() as $log) {
            $this->assertStringNotContainsString('person1@example.com', json_encode($log->toArray()));
        }

        // Metadata-only audit entries: file name, path, SHA-256, rule, count
        $raised = AuditLog::where('event', 'alert_raised')->where('rule', 'Bulk personal records')->firstOrFail();
        $this->assertSame('applicant_masterlist.csv', $raised->file_name);
        $this->assertSame($masterlist->sha256, $raised->sha256);
        $this->assertSame(12, $raised->finding_count);
        $this->assertTrue(AuditLog::where('event', 'scan_completed')->exists());

        // Dashboard bell: analysts for every alert, the DPO from Medium up
        $this->assertSame(2, SystemNotification::where('type', 'leakshield_alert')->where('target_role', 'Security Analyst')->count());
        $this->assertSame(1, SystemNotification::where('type', 'leakshield_alert')->where('target_role', 'Data Protection Officer')->count());
        $this->actingAs($this->dpo)->getJson('/api/notifications')->assertOk()
            ->assertJsonPath('counts.overdue', 1)->assertJsonPath('labels.overdue', 'High');

        // Email digest to the recipient (High only); email is switched off in tests, so it is recorded as disabled
        $email = EmailNotification::where('notification_type', 'leakshield_alert')->firstOrFail();
        $this->assertSame('dpo@example.org', $email->recipient_email);
        $this->assertStringNotContainsString('0917-555', json_encode($email->content));
    }

    public function test_renamed_copies_and_files_in_shared_folders_are_exfiltration_indicators(): void
    {
        $content = $this->masterlist(3);
        File::put($this->root . '/intake/applicants.csv', $content);
        File::put($this->root . '/shared/for_review_final.csv', $content);
        $intake = $this->folder('intake');
        $shared = $this->folder('shared', 'shared');

        $this->actingAs($this->analyst)->post('/leakshield/scans', ['folder_ids' => [$intake->id, $shared->id]]);

        $sharedAlerts = Alert::where('file_name', 'for_review_final.csv')->pluck('policy_name')->all();
        $this->assertContains('Renamed copy of a sensitive file', $sharedAlerts);
        $this->assertContains('Personal data in a shared or outgoing folder', $sharedAlerts);
        $this->assertNotContains('Bulk personal records', $sharedAlerts); // 3 records < 10

        // The original is not a copy of itself
        $this->assertNotContains('Renamed copy of a sensitive file', Alert::where('file_name', 'applicants.csv')->pluck('policy_name')->all());
        $copy = Alert::where('policy_name', 'Renamed copy of a sensitive file')->first();
        $this->assertStringContainsString('applicants.csv', $copy->reason);
    }

    public function test_rescanning_updates_alerts_instead_of_duplicating_them_until_resolved(): void
    {
        File::put($this->root . '/intake/list.csv', $this->masterlist(10));
        $intake = $this->folder('intake');

        $this->actingAs($this->analyst)->post('/leakshield/scans', ['folder_ids' => [$intake->id]]);
        $this->actingAs($this->analyst)->post('/leakshield/scans', ['folder_ids' => [$intake->id]]);
        $this->assertSame(1, Alert::where('policy_name', 'Bulk personal records')->count());
        $this->assertSame(0, Scan::latest('id')->first()->alerts_raised);

        // Resolved, then found again: a new alert (the exposure came back)
        $alert = Alert::where('policy_name', 'Bulk personal records')->first();
        $this->actingAs($this->dpo)->post("/leakshield/alerts/{$alert->id}/review", ['status' => 'resolved', 'note' => 'File moved to the restricted HR drive.']);
        $this->actingAs($this->analyst)->post('/leakshield/scans', ['folder_ids' => [$intake->id]]);
        $this->assertSame(2, Alert::where('policy_name', 'Bulk personal records')->count());

        // A changed file is a new exposure
        File::put($this->root . '/intake/list.csv', $this->masterlist(11));
        $this->actingAs($this->analyst)->post('/leakshield/scans', ['folder_ids' => [$intake->id]]);
        $this->assertSame(3, Alert::where('policy_name', 'Bulk personal records')->count());
    }

    public function test_an_unavailable_engine_fails_the_scan_with_a_clear_reason(): void
    {
        File::put($this->root . '/intake/list.csv', $this->masterlist(2));
        $intake = $this->folder('intake');
        $this->app->instance(DetectionEngine::class, new class extends FakeDetectionEngine {
            public function scan(array $files, array $minScores, array $context = [], array $custom = []): array
            {
                throw new EngineUnavailable('Presidio is not installed for this Python.');
            }
        });

        $this->actingAs($this->analyst)->post('/leakshield/scans', ['folder_ids' => [$intake->id]])->assertSessionHas('error');

        $scan = Scan::firstOrFail();
        $this->assertSame('failed', $scan->status);
        $this->assertStringContainsString('Presidio is not installed', $scan->error);
        $this->assertTrue(AuditLog::where('event', 'scan_failed')->exists());
        $this->assertSame(0, Alert::count());
    }

    public function test_disabled_detection_rules_are_not_sent_to_the_engine(): void
    {
        $engine = new FakeDetectionEngine;
        $this->app->instance(DetectionEngine::class, $engine);
        Detector::where('entity_type', 'PH_MOBILE')->update(['is_enabled' => false]);
        File::put($this->root . '/intake/list.csv', $this->masterlist(2));

        $this->actingAs($this->analyst)->post('/leakshield/scans', ['folder_ids' => [$this->folder('intake')->id]]);

        $this->assertArrayNotHasKey('PH_MOBILE', $engine->lastMinScores);
        $this->assertArrayHasKey('EMAIL_ADDRESS', $engine->lastMinScores);
        $this->assertSame(['tin', 'tax', 'taxpayer', 'bir'], $engine->lastContext['PH_TIN']);
    }

    // ── Alert review ───────────────────────────────────────────────────────────────────────────────────────────

    public function test_alert_review_rejects_invalid_input_and_records_the_reviewer(): void
    {
        File::put($this->root . '/intake/list.csv', $this->masterlist(10));
        $this->actingAs($this->analyst)->post('/leakshield/scans', ['folder_ids' => [$this->folder('intake')->id]]);
        $alert = Alert::where('policy_name', 'Bulk personal records')->firstOrFail();
        $url = "/leakshield/alerts/{$alert->id}/review";

        $this->actingAs($this->analyst)->post($url, ['status' => 'closed'])->assertSessionHasErrors('status');
        $this->actingAs($this->analyst)->post($url, ['status' => 'valid', 'note' => str_repeat('x', 501)])->assertSessionHasErrors('note');
        $this->actingAs($this->analyst)->post($url, ['status' => 'false_positive'])->assertSessionHasErrors('note');
        // Only the DPO resolves
        $this->actingAs($this->analyst)->post($url, ['status' => 'resolved'])->assertSessionHasErrors('status');
        // Administrators do not review alerts
        $this->actingAs($this->admin)->post($url, ['status' => 'valid'])->assertForbidden();

        $this->actingAs($this->analyst)->post($url, ['status' => 'valid', 'note' => 'Confirmed: a full applicant export.'])->assertSessionHasNoErrors();
        $alert->refresh();
        $this->assertSame('valid', $alert->status);
        $this->assertSame($this->analyst->id, $alert->reviewed_by);

        $this->actingAs($this->dpo)->post($url, ['status' => 'resolved', 'note' => 'Restricted to HR.'])->assertSessionHasNoErrors();
        $this->assertNotNull($alert->refresh()->resolved_at);

        $history = AuditLog::where('event', 'alert_reviewed')->where('alert_id', $alert->id)->orderBy('id')->get();
        $this->assertCount(2, $history);
        $this->assertSame('Andy Tester', $history[0]->user_name);
        $this->assertStringContainsString('Open → Valid', $history[0]->description);
    }

    // ── Policies ───────────────────────────────────────────────────────────────────────────────────────────────

    public function test_policy_changes_need_the_dpos_approval_before_they_are_enforced(): void
    {
        $policy = Policy::where('name', 'Bulk personal records')->first();
        $payload = [
            'name' => $policy->name, 'description' => $policy->description, 'match_type' => 'record_count',
            'entity_types' => $policy->entity_types, 'threshold' => 5, 'severity' => 'high', 'folder_kinds' => [], 'is_enabled' => true,
        ];

        $this->actingAs($this->dpo)->put("/leakshield/policies/{$policy->id}", $payload)->assertSessionHasNoErrors();
        $policy->refresh();
        $this->assertSame('draft', $policy->approval_status);
        $this->assertFalse(Policy::enforced()->whereKey($policy->id)->exists());

        $this->actingAs($this->dpo)->post("/leakshield/policies/{$policy->id}/approve");
        $policy->refresh();
        $this->assertSame('approved', $policy->approval_status);
        $this->assertSame($this->dpo->id, $policy->approved_by);
        $this->assertTrue(AuditLog::where('event', 'policy_approved')->where('rule', $policy->name)->exists());

        // A new policy starts as a draft
        $this->actingAs($this->dpo)->post('/leakshield/policies', ['name' => 'PhilSys numbers', 'match_type' => 'entity_count', 'entity_types' => ['PH_PHILSYS'], 'threshold' => 1, 'severity' => 'medium', 'is_enabled' => true])
            ->assertSessionHasNoErrors();
        $this->assertSame('draft', Policy::where('name', 'PhilSys numbers')->value('approval_status'));
        $this->actingAs($this->dpo)->post('/leakshield/policies', ['name' => 'Bad', 'match_type' => 'entity_count', 'entity_types' => ['NOT_A_TYPE'], 'threshold' => 1, 'severity' => 'medium', 'is_enabled' => true])
            ->assertSessionHasErrors('entity_types.0');
    }

    public function test_policy_evaluator_counts_records_once_and_respects_folder_scope(): void
    {
        $evaluator = new PolicyEvaluator;
        $file = [
            'entity_counts'  => ['PH_MOBILE' => 10, 'EMAIL_ADDRESS' => 10, 'PERSON' => 25],
            'entity_records' => ['PH_MOBILE' => range(1, 10), 'EMAIL_ADDRESS' => range(1, 10), 'PERSON' => range(1, 25)],
        ];
        $bulk = new Policy(['name' => 'Bulk', 'match_type' => 'record_count', 'entity_types' => ['PH_MOBILE', 'EMAIL_ADDRESS'], 'threshold' => 10, 'severity' => 'high']);
        $shared = new Policy(['name' => 'Shared', 'match_type' => 'entity_count', 'entity_types' => ['PH_MOBILE'], 'threshold' => 1, 'severity' => 'high', 'folder_kinds' => ['shared', 'outgoing']]);
        $copy = new Policy(['name' => 'Copy', 'match_type' => 'renamed_copy', 'entity_types' => ['PH_MOBILE'], 'threshold' => 1, 'severity' => 'medium']);

        $internal = $evaluator->evaluate($file, [$bulk, $shared, $copy], 'internal');
        $this->assertCount(1, $internal);
        $this->assertSame(10, $internal[0]['count']); // the same 10 rows, not 20

        $outgoing = $evaluator->evaluate($file, [$bulk, $shared, $copy], 'outgoing', ['file_name' => 'original.csv', 'folder' => 'Intake']);
        $this->assertSame(['Bulk', 'Shared', 'Copy'], array_map(fn ($m) => $m['policy']->name, $outgoing));
    }

    // ── Reports and audit log ──────────────────────────────────────────────────────────────────────────────────

    public function test_masked_csv_report_export_is_logged(): void
    {
        File::put($this->root . '/intake/list.csv', $this->masterlist(10));
        $this->actingAs($this->analyst)->post('/leakshield/scans', ['folder_ids' => [$this->folder('intake')->id]]);

        $this->actingAs($this->admin)->get('/leakshield/reports/export')->assertForbidden();
        $response = $this->actingAs($this->dpo)->get('/leakshield/reports/export?kind=alerts');
        $response->assertOk();
        $csv = $response->streamedContent();

        $this->assertStringContainsString('Bulk personal records', $csv);
        $this->assertStringContainsString('09XX-XXX-0001', $csv);
        $this->assertStringNotContainsString('0917-555-0001', $csv);
        $this->assertStringNotContainsString('person1@example.com', $csv);
        $this->assertTrue(AuditLog::where('event', 'report_exported')->where('user_id', $this->dpo->id)->exists());

        $this->actingAs($this->analyst)->get('/leakshield/reports?kind=files')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('leakshield/reports/Index')->where('report.kind', 'files')->where('report.total', 1));
    }

    public function test_every_leakshield_page_renders_for_its_roles(): void
    {
        File::put($this->root . '/intake/list.csv', $this->masterlist(10));
        $this->actingAs($this->analyst)->post('/leakshield/scans', ['folder_ids' => [$this->folder('intake')->id]]);
        $scan = Scan::firstOrFail();
        $file = ScanFile::firstOrFail();
        $alert = Alert::firstOrFail();

        $pages = [
            [$this->analyst, '/leakshield', 'leakshield/Dashboard'],
            [$this->analyst, '/leakshield/scans', 'leakshield/scans/Index'],
            [$this->analyst, "/leakshield/scans/{$scan->id}?view=flagged", 'leakshield/scans/Show'],
            [$this->analyst, "/leakshield/files/{$file->id}?type=PH_MOBILE", 'leakshield/scans/File'],
            [$this->analyst, '/leakshield/alerts?status=all&severity=high&search=list', 'leakshield/alerts/Index'],
            [$this->dpo, "/leakshield/alerts/{$alert->id}", 'leakshield/alerts/Show'],
            [$this->dpo, '/leakshield/rules', 'leakshield/rules/Detectors'],
            [$this->dpo, '/leakshield/policies', 'leakshield/rules/Policies'],
            [$this->dpo, '/leakshield/reports?period=week', 'leakshield/reports/Index'],
            [$this->dpo, '/leakshield/audit-log?event=alert_raised', 'leakshield/audit/Index'],
            [$this->admin, '/leakshield/folders', 'leakshield/folders/Index'],
            [$this->admin, '/leakshield/recipients', 'leakshield/recipients/Index'],
            [$this->admin, '/leakshield/settings', 'leakshield/settings/Index'],
        ];
        foreach ($pages as [$user, $url, $component]) {
            $this->actingAs($user)->get($url)->assertOk()->assertInertia(fn (AssertableInertia $page) => $page->component($component));
        }

        // Masked findings of the file, never raw values
        $this->actingAs($this->analyst)->get("/leakshield/files/{$file->id}")
            ->assertInertia(fn (AssertableInertia $page) => $page->where('findings.0.masked_value', '09XX-XXX-0001'));

        // Opening an alert clears its bell entry for that role
        $this->assertSame(0, SystemNotification::where('target_role', 'Data Protection Officer')->where('action_url', "/leakshield/alerts/{$alert->id}")->where('is_read', false)->count());
    }

    public function test_audit_entries_cannot_be_changed_or_deleted(): void
    {
        $log = AuditLog::create(['event' => 'settings_updated', 'description' => 'x', 'created_at' => now()]);

        $this->expectException(LogicException::class);
        $log->update(['description' => 'changed']);
    }

    public function test_settings_and_recipients_are_managed_by_the_administrator(): void
    {
        $this->actingAs($this->admin)->put('/leakshield/settings', [
            'email_alerts_enabled' => false, 'scheduled_scans_enabled' => true, 'retention_days' => 90,
            'backups_enabled' => true, 'backups_keep' => 7, 'scheduled_reports_enabled' => true,
        ])->assertSessionHasNoErrors();
        $this->assertFalse(\App\Models\LeakShield\Setting::flag('email_alerts_enabled'));

        $this->actingAs($this->admin)->post('/leakshield/recipients', ['name' => 'Desk', 'email' => 'not-an-email', 'min_severity' => 'high', 'is_active' => true])
            ->assertSessionHasErrors('email');
        $this->actingAs($this->admin)->post('/leakshield/recipients', ['name' => 'Desk', 'email' => 'desk@example.org', 'min_severity' => 'medium', 'is_active' => true])
            ->assertSessionHasNoErrors();
        $this->actingAs($this->dpo)->post('/leakshield/recipients', ['name' => 'X', 'email' => 'x@example.org', 'min_severity' => 'high', 'is_active' => true])
            ->assertForbidden();
    }

    public function test_scheduled_scans_run_only_due_folders(): void
    {
        File::put($this->root . '/intake/list.csv', $this->masterlist(1));
        $due = $this->folder('intake');
        $due->update(['schedule' => 'hourly']);
        $manual = $this->folder('shared', 'shared');

        $this->artisan('leakshield:scan --due')->assertSuccessful();

        $scan = Scan::firstOrFail();
        $this->assertSame('scheduled', $scan->trigger);
        $this->assertSame([$due->id], array_column($scan->folders, 'id'));
        $this->assertNotNull($due->refresh()->last_scanned_at);
        $this->assertNull($manual->refresh()->last_scanned_at);

        // Not due again within the hour
        $this->artisan('leakshield:scan --due')->assertSuccessful();
        $this->assertSame(1, Scan::count());
    }
}

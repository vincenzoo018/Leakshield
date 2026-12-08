<?php

/*
|--------------------------------------------------------------------------
| LeakShield: Data Leak Prevention Monitor
|--------------------------------------------------------------------------
|
| LeakShield scans administrator-approved folders for sensitive personal data with Microsoft Presidio (leakshield/,
| a Python engine run by App\Services\LeakShield\PresidioEngine), masks every finding, raises severity-based alerts
| when a file matches a data protection policy, and keeps only file and rule metadata. It identifies, masks and
| reports; it never deletes, moves or blocks a file: that decision stays with the DPO and the IT staff.
|
*/

$venvPython = PHP_OS_FAMILY === 'Windows'
    ? base_path('leakshield/.venv/Scripts/python.exe')
    : base_path('leakshield/.venv/bin/python');

return [

    // ── Metadata database ──────────────────────────────────────────────────────────────────────────────────────
    // Blank: TrackNGo's own database (MySQL), in the leakshield_* tables. Optional: "leakshield" for a separate
    // SQLite file (database/leakshield.sqlite, the "leakshield" connection in config/database.php; needs pdo_sqlite).
    'database' => [
        'connection' => env('LEAKSHIELD_DB_CONNECTION') ?: null,
        // Backups of the metadata database (Settings → Back up now, and daily by the scheduler)
        'backup_path' => storage_path('app/leakshield/backups'),
        // Scheduled masked report exports (weekly by the scheduler)
        'export_path' => storage_path('app/leakshield/reports'),
    ],

    // ── Detection engine ───────────────────────────────────────────────────────────────────────────────────────
    'engine' => [
        // Python with presidio-analyzer, presidio-anonymizer and spaCy installed (leakshield/requirements.txt).
        // Defaults to the project's virtual environment, then to "python" on the PATH.
        'python'  => env('LEAKSHIELD_PYTHON') ?: (is_file($venvPython) ? $venvPython : 'python'),
        'script'  => base_path('leakshield/scan.py'),
        'samples' => base_path('leakshield/generate_samples.py'),
        // spaCy model used by Presidio for names, places and dates (en_core_web_lg is more accurate, 560 MB)
        'spacy_model' => env('LEAKSHIELD_SPACY_MODEL') ?: 'en_core_web_sm',
        // Seconds one scan may take (all files of the scan are analyzed in one engine run)
        'timeout' => (int) (env('LEAKSHIELD_SCAN_TIMEOUT') ?: 600),
    ],

    // ── Approved folders ───────────────────────────────────────────────────────────────────────────────────────
    // An Administrator may only register folders inside these roots, so LeakShield can never be pointed at the
    // rest of the server. Separate several roots with ";" in LEAKSHIELD_ALLOWED_ROOTS (blank = the default).
    'allowed_roots' => array_values(array_filter(array_map('trim', explode(';', (string) (
        env('LEAKSHIELD_ALLOWED_ROOTS') ?: storage_path('app/leakshield')
    ))))),

    // Where the demo folders and their synthetic (Faker) test files are created
    'sample_root' => storage_path('app/leakshield/approved'),

    // File types the scanner can read; each approved folder allows a subset of them
    'supported_extensions' => ['txt', 'csv', 'docx', 'pdf', 'xlsx', 'log', 'md', 'json', 'xml', 'yml', 'yaml', 'env', 'ini', 'conf', 'pem'],
    'default_extensions'   => ['txt', 'csv', 'docx', 'pdf', 'xlsx'],

    // ── Limits ─────────────────────────────────────────────────────────────────────────────────────────────────
    'max_file_mb'           => (int) (env('LEAKSHIELD_MAX_FILE_MB') ?: 20),
    'max_files_per_scan'    => (int) (env('LEAKSHIELD_MAX_FILES_PER_SCAN') ?: 500),
    // Characters read from one file (very large files are scanned up to this point and marked "truncated")
    'max_chars_per_file'    => (int) (env('LEAKSHIELD_MAX_CHARS_PER_FILE') ?: 2000000),
    // Masked findings kept per file for the findings view; counts are always exact
    'max_findings_per_file' => (int) (env('LEAKSHIELD_MAX_FINDINGS_PER_FILE') ?: 500),

    // Demo accounts (admin / DPO / analyst) listed on the login page until their passwords are changed.
    // Never shown when APP_ENV=production.
    'demo_accounts_on_login' => (bool) env('LEAKSHIELD_DEMO_LOGIN', true),

    // ── Roles (RBAC) ───────────────────────────────────────────────────────────────────────────────────────────
    'roles' => [
        'admin'   => 'Admin',
        'dpo'     => 'Data Protection Officer',
        'analyst' => 'Security Analyst',
    ],

    // What each role may do in LeakShield. Checked on every request by the leakshield:<permission> middleware;
    // hiding a button is never the only protection.
    'permissions' => [
        // Dashboard, scan history, alerts and masked findings
        'view'              => ['Admin', 'Data Protection Officer', 'Security Analyst'],
        // Security Analyst: run scans on approved test files
        'scan'              => ['Security Analyst'],
        // Security Analyst: investigate alerts and mark them valid or false positive
        'alerts.review'     => ['Security Analyst', 'Data Protection Officer'],
        // Data Protection Officer: the decision on a confirmed exposure (Resolved)
        'alerts.resolve'    => ['Data Protection Officer'],
        // Data Protection Officer: define and approve detection rules and policy thresholds
        'rules.manage'      => ['Data Protection Officer'],
        // Administrator: user accounts and roles, approved folders and allowed file types, alert recipients, settings
        'users.manage'      => ['Admin'],
        'folders.manage'    => ['Admin'],
        'recipients.manage' => ['Admin'],
        'settings.manage'   => ['Admin'],
        // Administrator (and the DPO, for compliance) view the metadata-only audit log
        'audit.view'        => ['Admin', 'Data Protection Officer'],
        // DPO (compliance reports) and Security Analyst (masked reports)
        'reports.export'    => ['Data Protection Officer', 'Security Analyst'],
    ],

    // Dashboard (bell) notifications: the lowest severity each role is notified of
    'bell' => [
        'Security Analyst'        => 'low',
        'Data Protection Officer' => 'medium',
    ],
];

<?php

namespace App\Support\LeakShield;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * LeakShield's tables. Only file and rule metadata: names, paths, SHA-256 hashes, counts, masked values and times.
 * No table has a column for a raw detected value or for file contents.
 *
 * User accounts live in TrackNGo's database, so LeakShield refers to them by id only (no foreign key): the tables
 * can then sit in LeakShield's own SQLite file. Creating is idempotent (a table that exists is left alone).
 */
class LeakShieldSchema
{
    /** In dependency order (parents first) */
    public const TABLES = [
        'leakshield_folders',
        'leakshield_detectors',
        'leakshield_policies',
        'leakshield_scans',
        'leakshield_scan_files',
        'leakshield_findings',
        'leakshield_alerts',
        'leakshield_alert_recipients',
        'leakshield_audit_logs',
        'leakshield_settings',
    ];

    public static function create(string $connection): void
    {
        $schema = Schema::connection($connection);
        $userRef = fn (Blueprint $table, string $column) => $table->unsignedBigInteger($column)->nullable()->index();

        if (!$schema->hasTable('leakshield_folders')) {
            $schema->create('leakshield_folders', function (Blueprint $table) use ($userRef) {
                $table->id();
                $table->string('name', 100);
                $table->string('path', 500);
                // internal | shared | outgoing (shared and outgoing folders are exfiltration indicators)
                $table->string('kind', 20)->default('internal');
                $table->json('allowed_extensions');
                $table->boolean('recursive')->default(true);
                // manual | hourly | daily | weekly
                $table->string('schedule', 10)->default('manual');
                $table->boolean('is_active')->default(true);
                $table->string('description', 255)->nullable();
                $table->dateTime('last_scanned_at')->nullable();
                $userRef($table, 'created_by');
                $table->timestamps();
            });
        }

        // Detection Rules: one row per entity type the engine detects (built in, or a custom pattern of the DPO)
        if (!$schema->hasTable('leakshield_detectors')) {
            $schema->create('leakshield_detectors', function (Blueprint $table) use ($userRef) {
                $table->id();
                $table->string('entity_type', 40)->unique();
                $table->string('label', 80);
                // personal | contact | identifier | financial | secret | technical
                $table->string('category', 20);
                // ner | pattern | checksum
                $table->string('method', 20);
                $table->string('description', 255)->nullable();
                $table->decimal('min_score', 3, 2)->default(0.5);
                $table->json('context_words')->nullable();
                $table->boolean('supports_context')->default(false);
                $table->boolean('is_enabled')->default(true);
                // Custom pattern rules defined by the DPO (no engine change needed)
                $table->boolean('is_custom')->default(false);
                $table->string('pattern', 300)->nullable();
                $table->decimal('base_score', 3, 2)->nullable();
                // last4 | full
                $table->string('mask_style', 10)->nullable();
                $userRef($table, 'created_by');
                $userRef($table, 'updated_by');
                $table->timestamps();
            });
        }

        // Policies: thresholds and severity; only approved and enabled policies raise alerts
        if (!$schema->hasTable('leakshield_policies')) {
            $schema->create('leakshield_policies', function (Blueprint $table) use ($userRef) {
                $table->id();
                $table->string('name', 100);
                $table->string('description', 255)->nullable();
                // entity_count | record_count | renamed_copy
                $table->string('match_type', 20);
                $table->json('entity_types');
                $table->unsignedInteger('threshold')->default(1);
                // low | medium | high
                $table->string('severity', 10);
                // null = every folder; otherwise only files in folders of these kinds
                $table->json('folder_kinds')->nullable();
                $table->boolean('is_enabled')->default(true);
                // draft | approved: a changed threshold, severity or scope needs the DPO's approval again
                $table->string('approval_status', 10)->default('draft');
                $userRef($table, 'approved_by');
                $table->dateTime('approved_at')->nullable();
                $userRef($table, 'created_by');
                $userRef($table, 'updated_by');
                $table->timestamps();
            });
        }

        if (!$schema->hasTable('leakshield_scans')) {
            $schema->create('leakshield_scans', function (Blueprint $table) use ($userRef) {
                $table->id();
                // on_demand | scheduled
                $table->string('trigger', 12);
                // running | completed | failed
                $table->string('status', 12)->default('running');
                $userRef($table, 'started_by');
                // Folders scanned, as they were named then: [{id, name, kind}]
                $table->json('folders');
                $table->json('engine')->nullable();
                $table->unsignedInteger('files_scanned')->default(0);
                $table->unsignedInteger('files_flagged')->default(0);
                $table->unsignedInteger('files_failed')->default(0);
                $table->unsignedInteger('files_skipped')->default(0);
                $table->unsignedInteger('findings_total')->default(0);
                $table->unsignedInteger('alerts_raised')->default(0);
                $table->string('error', 500)->nullable();
                $table->dateTime('started_at');
                $table->dateTime('finished_at')->nullable();
                $table->timestamps();
                $table->index(['status', 'started_at']);
            });
        }

        if (!$schema->hasTable('leakshield_scan_files')) {
            $schema->create('leakshield_scan_files', function (Blueprint $table) {
                $table->id();
                $table->foreignId('scan_id')->constrained('leakshield_scans')->cascadeOnDelete();
                $table->foreignId('folder_id')->nullable()->constrained('leakshield_folders')->nullOnDelete();
                $table->string('file_name', 255);
                $table->string('relative_path', 500);
                $table->string('path', 1000);
                $table->string('extension', 10);
                $table->unsignedBigInteger('size_bytes')->default(0);
                // SHA-256 fingerprint: identifies the file (and renamed copies of it) without keeping its contents
                $table->char('sha256', 64)->nullable()->index();
                // scanned | failed | skipped
                $table->string('status', 12);
                $table->string('error', 255)->nullable();
                $table->unsignedInteger('records')->default(0);
                $table->unsignedInteger('findings_total')->default(0);
                // Counts per entity type only, e.g. {"PH_MOBILE": 60}
                $table->json('entity_counts')->nullable();
                $table->json('max_scores')->nullable();
                $table->boolean('truncated')->default(false);
                $table->string('note', 255)->nullable();
                $table->boolean('is_flagged')->default(false);
                $table->timestamps();
            });
        }

        // Masked findings (Presidio Anonymizer output): never the raw value, never the surrounding text
        if (!$schema->hasTable('leakshield_findings')) {
            $schema->create('leakshield_findings', function (Blueprint $table) {
                $table->id();
                $table->foreignId('scan_file_id')->constrained('leakshield_scan_files')->cascadeOnDelete();
                $table->string('entity_type', 40);
                $table->string('masked_value', 100);
                $table->decimal('score', 3, 2);
                $table->string('location', 100);
                // ner | pattern | checksum
                $table->string('method', 12);
                $table->boolean('context_boosted')->default(false);
                $table->index(['scan_file_id', 'entity_type']);
            });
        }

        if (!$schema->hasTable('leakshield_alerts')) {
            $schema->create('leakshield_alerts', function (Blueprint $table) use ($userRef) {
                $table->id();
                // One alert per policy, file path and file content; a later scan of the same file updates it
                $table->char('dedupe_key', 64)->index();
                $table->foreignId('policy_id')->nullable()->constrained('leakshield_policies')->nullOnDelete();
                $table->string('policy_name', 100);
                $table->foreignId('scan_id')->nullable()->constrained('leakshield_scans')->nullOnDelete();
                $table->foreignId('scan_file_id')->nullable()->constrained('leakshield_scan_files')->nullOnDelete();
                $table->foreignId('last_scan_id')->nullable()->constrained('leakshield_scans')->nullOnDelete();
                $table->foreignId('folder_id')->nullable()->constrained('leakshield_folders')->nullOnDelete();
                $table->string('folder_kind', 20)->nullable();
                $table->string('severity', 10);
                // open | valid | false_positive | resolved
                $table->string('status', 20)->default('open');
                $table->string('file_name', 255);
                $table->string('file_path', 1000);
                $table->string('extension', 10);
                $table->char('sha256', 64)->nullable();
                $table->unsignedInteger('match_count');
                $table->json('entity_counts');
                $table->string('reason', 255);
                $table->dateTime('first_seen_at');
                $table->dateTime('last_seen_at');
                $userRef($table, 'reviewed_by');
                $table->dateTime('reviewed_at')->nullable();
                $table->string('review_note', 500)->nullable();
                $table->dateTime('resolved_at')->nullable();
                $table->dateTime('emailed_at')->nullable();
                $table->timestamps();
                $table->index(['status', 'severity']);
                $table->index('first_seen_at');
            });
        }

        if (!$schema->hasTable('leakshield_alert_recipients')) {
            $schema->create('leakshield_alert_recipients', function (Blueprint $table) use ($userRef) {
                $table->id();
                $table->string('name', 100);
                $table->string('email', 100);
                // The lowest severity emailed to this recipient
                $table->string('min_severity', 10)->default('high');
                $table->boolean('is_active')->default(true);
                $userRef($table, 'created_by');
                $table->timestamps();
            });
        }

        // Metadata-only audit log: file name, path, SHA-256, rule, count and time. Rows are never changed.
        if (!$schema->hasTable('leakshield_audit_logs')) {
            $schema->create('leakshield_audit_logs', function (Blueprint $table) use ($userRef) {
                $table->id();
                $table->string('event', 40)->index();
                $userRef($table, 'user_id');
                $table->string('user_name', 150)->nullable();
                $table->string('user_role', 50)->nullable();
                $table->unsignedBigInteger('scan_id')->nullable()->index();
                $table->unsignedBigInteger('alert_id')->nullable()->index();
                $table->string('file_name', 255)->nullable();
                $table->string('file_path', 1000)->nullable();
                $table->char('sha256', 64)->nullable();
                $table->string('rule', 100)->nullable();
                $table->unsignedInteger('finding_count')->nullable();
                $table->string('description', 500);
                $table->string('ip_address', 45)->nullable();
                $table->dateTime('created_at')->index();
            });
        }

        if (!$schema->hasTable('leakshield_settings')) {
            $schema->create('leakshield_settings', function (Blueprint $table) use ($userRef) {
                $table->string('key', 60)->primary();
                $table->text('value')->nullable();
                $userRef($table, 'updated_by');
                $table->timestamps();
            });
        }
    }

    /** Columns added after the first release, for databases created before them */
    public static function upgrade(string $connection): void
    {
        $schema = Schema::connection($connection);
        if ($schema->hasTable('leakshield_detectors') && !$schema->hasColumn('leakshield_detectors', 'is_custom')) {
            $schema->table('leakshield_detectors', function (Blueprint $table) {
                $table->boolean('is_custom')->default(false);
                $table->string('pattern', 300)->nullable();
                $table->decimal('base_score', 3, 2)->nullable();
                $table->string('mask_style', 10)->nullable();
                $table->unsignedBigInteger('created_by')->nullable();
            });
        }
    }

    public static function drop(string $connection): void
    {
        $schema = Schema::connection($connection);
        $schema->disableForeignKeyConstraints();
        foreach (array_reverse(self::TABLES) as $table) {
            $schema->dropIfExists($table);
        }
        $schema->enableForeignKeyConstraints();
    }

    /** @return array<string, int> row count of every LeakShield table on the connection (missing tables omitted) */
    public static function counts(string $connection): array
    {
        $schema = Schema::connection($connection);
        $counts = [];
        foreach (self::TABLES as $table) {
            if ($schema->hasTable($table)) {
                $counts[$table] = (int) \Illuminate\Support\Facades\DB::connection($connection)->table($table)->count();
            }
        }

        return $counts;
    }
}

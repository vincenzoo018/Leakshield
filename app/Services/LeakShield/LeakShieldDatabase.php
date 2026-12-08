<?php

namespace App\Services\LeakShield;

use App\Models\LeakShield\Setting;
use App\Models\User;
use App\Support\LeakShield\LeakShieldDb;
use App\Support\LeakShield\LeakShieldSchema;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * LeakShield's metadata in the database (TrackNGo's MySQL by default): where it is, backups of it and the scheduled
 * masked report exports. The server is a single point of failure (PDF: Network Topology); regular backups and
 * scheduled report exports are the mitigation. Backups hold metadata only, never a detected value.
 */
class LeakShieldDatabase
{
    private const BACKUP_PATTERN = '/^leakshield-\d{8}-\d{6}\.(sqlite|json)$/';

    private const EXPORT_PATTERN = '/^leakshield-(alerts|files)-\d{4}-\d{2}-\d{2}-to-\d{4}-\d{2}-\d{2}\.csv$/';

    public function __construct(protected AuditLogger $audit, protected LeakShieldReports $reports) {}

    /** @return array<string, mixed> for the Settings page */
    public function status(): array
    {
        $connection = LeakShieldDb::connection();
        $path = LeakShieldDb::sqlitePath();

        return [
            'connection'       => $connection,
            'driver'           => LeakShieldDb::driver(),
            'description'      => LeakShieldDb::describe(),
            'uses_sqlite_file' => LeakShieldDb::usesSqliteFile(),
            'size_bytes'       => LeakShieldDb::usesSqliteFile() && is_file($path) ? (int) filesize($path) : null,
            'tables'           => LeakShieldSchema::counts($connection),
            'backups'          => $this->files((string) config('leakshield.database.backup_path'), self::BACKUP_PATTERN),
        ];
    }

    /**
     * A backup of LeakShield's tables, then the oldest backups beyond the "keep" setting are removed. On MySQL it is a
     * JSON file with every leakshield_* table; with the optional SQLite file it is a consistent copy of that file.
     */
    public function backup(?User $actor = null): string
    {
        $dir = (string) config('leakshield.database.backup_path');
        @mkdir($dir, 0775, true);
        $stamp = now(config('arta.timezone', 'Asia/Manila'))->format('Ymd-His');
        $connection = LeakShieldDb::connection();

        if (LeakShieldDb::usesSqliteFile()) {
            // VACUUM INTO writes a consistent copy while LeakShield keeps working
            $path = $dir . DIRECTORY_SEPARATOR . "leakshield-{$stamp}.sqlite";
            DB::connection($connection)->statement('VACUUM INTO ' . DB::connection($connection)->getPdo()->quote($path));
        } else {
            $path = $dir . DIRECTORY_SEPARATOR . "leakshield-{$stamp}.json";
            $dump = [];
            foreach (LeakShieldSchema::TABLES as $table) {
                if (Schema::connection($connection)->hasTable($table)) {
                    $dump[$table] = DB::connection($connection)->table($table)->get()->map(fn ($r) => (array) $r)->all();
                }
            }
            file_put_contents($path, json_encode([
                'leakshield_backup' => 1,
                'database'          => LeakShieldDb::describe(),
                'created_at'        => now()->toIso8601String(),
                'tables'            => $dump,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        }

        $this->prune($dir, self::BACKUP_PATTERN, max(1, (int) Setting::get('backups_keep')));
        $this->audit->log('backup_created', 'Backup of LeakShield\'s tables (' . round(filesize($path) / 1024, 1) . ' KB, metadata only)', [
            'file_name' => basename($path),
            'file_path' => $path,
            'sha256'    => hash_file('sha256', $path),
        ], $actor);

        return $path;
    }

    /**
     * Masked CSV exports of the last 7 days (alerts and scan results) saved on the server
     *
     * @return string[] file names written
     */
    public function exportReports(?User $actor = null): array
    {
        $dir = (string) config('leakshield.database.export_path');
        @mkdir($dir, 0775, true);
        $tz = config('arta.timezone', 'Asia/Manila');
        $from = now($tz)->subDays(6)->format('Y-m-d');
        $to = now($tz)->format('Y-m-d');

        $written = [];
        foreach (['alerts', 'files'] as $kind) {
            $filters = $this->reports->filters(['kind' => $kind, 'from' => $from, 'to' => $to]);
            $name = "leakshield-{$kind}-{$from}-to-{$to}.csv";
            $rows = $this->reports->saveCsv($filters, $dir . DIRECTORY_SEPARATOR . $name);
            $this->reports->logExport($filters, 'Scheduled CSV', $rows, $actor);
            $written[] = $name;
        }
        $this->prune($dir, self::EXPORT_PATTERN, 52);
        $this->audit->log('reports_archived', 'Masked weekly report exports saved on the server (' . implode(', ', $written) . ')', [
            'file_path' => $dir,
        ], $actor);

        return $written;
    }

    /** @return array<int, array{name: string, size: int, created_at: string}> */
    public function exports(): array
    {
        return $this->files((string) config('leakshield.database.export_path'), self::EXPORT_PATTERN);
    }

    /** Full path of a backup / export by name, or null (names are checked, so no other file can be reached) */
    public function backupPath(string $name): ?string
    {
        return $this->safePath((string) config('leakshield.database.backup_path'), $name, self::BACKUP_PATTERN);
    }

    public function exportPath(string $name): ?string
    {
        return $this->safePath((string) config('leakshield.database.export_path'), $name, self::EXPORT_PATTERN);
    }

    // ── Helpers ────────────────────────────────────────────────────────────────────────────────────────────────

    /** @return array<int, array{name: string, size: int, created_at: string}> newest first */
    private function files(string $dir, string $pattern): array
    {
        if (!is_dir($dir)) {
            return [];
        }
        $files = [];
        foreach (scandir($dir) ?: [] as $name) {
            if (preg_match($pattern, $name) && is_file($dir . DIRECTORY_SEPARATOR . $name)) {
                $full = $dir . DIRECTORY_SEPARATOR . $name;
                $files[] = ['name' => $name, 'size' => (int) filesize($full), 'created_at' => date(DATE_ATOM, (int) filemtime($full))];
            }
        }
        usort($files, fn ($a, $b) => strcmp($b['created_at'] . $b['name'], $a['created_at'] . $a['name']));

        return $files;
    }

    private function prune(string $dir, string $pattern, int $keep): void
    {
        foreach (array_slice($this->files($dir, $pattern), $keep) as $old) {
            @unlink($dir . DIRECTORY_SEPARATOR . $old['name']);
        }
    }

    private function safePath(string $dir, string $name, string $pattern): ?string
    {
        if (!preg_match($pattern, $name)) {
            return null;
        }
        $path = $dir . DIRECTORY_SEPARATOR . $name;

        return is_file($path) ? $path : null;
    }
}

<?php

namespace App\Services\LeakShield;

use App\Contracts\LeakShield\DetectionEngine;
use App\Models\LeakShield\Alert;
use App\Models\LeakShield\Detector;
use App\Models\LeakShield\Finding;
use App\Models\LeakShield\Folder;
use App\Models\LeakShield\Policy;
use App\Models\LeakShield\Scan;
use App\Models\LeakShield\ScanFile;
use App\Models\User;
use Illuminate\Support\Collection;
use App\Support\LeakShield\LeakShieldDb;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * One scan of approved folders, following the System Flow:
 *   1 select approved files  2 extract text  3 detect (Presidio)  4 apply policies  5 mask (in the engine)
 *   6 alert  7 log metadata  8 masked reports (from what is stored here)
 * Files are only read: LeakShield never moves, changes or deletes them.
 */
class ScanService
{
    private const LOCK = 'leakshield:scan';

    public function __construct(
        protected DetectionEngine $engine,
        protected FolderGuard $guard,
        protected PolicyEvaluator $evaluator,
        protected AlertService $alerts,
        protected AuditLogger $audit,
    ) {}

    /**
     * @param  Collection<int, Folder>  $folders
     *
     * @throws RuntimeException when another scan is still running
     */
    public function run(Collection $folders, ?User $actor, string $trigger = 'on_demand'): Scan
    {
        $lock = Cache::lock(self::LOCK, (int) config('leakshield.engine.timeout', 600) + 120);
        if (!$lock->get()) {
            throw new RuntimeException('Another LeakShield scan is running. Try again when it has finished.');
        }

        try {
            @set_time_limit((int) config('leakshield.engine.timeout', 600) + 120);

            return $this->scan($folders->filter(fn (Folder $f) => $f->is_active)->values(), $actor, $trigger);
        } finally {
            $lock->release();
        }
    }

    private function scan(Collection $folders, ?User $actor, string $trigger): Scan
    {
        $scan = Scan::create([
            'trigger'    => $trigger,
            'status'     => 'running',
            'started_by' => $actor?->id,
            'folders'    => $folders->map(fn (Folder $f) => ['id' => $f->id, 'name' => $f->name, 'kind' => $f->kind])->all(),
            'started_at' => now(),
        ]);
        $scan->setRelation('starter', $actor);
        $this->audit->log('scan_started', ($trigger === 'scheduled' ? 'Scheduled' : 'On-demand') . ' scan of ' . $folders->count() . ' approved folder(s): ' . $folders->pluck('name')->join(', '), ['scan_id' => $scan->id], $actor);

        if ($folders->isEmpty()) {
            return $this->fail($scan, 'No active approved folder was selected.', $actor);
        }

        // Step 1: the files of the approved folders (allowed types only, within the size and count limits)
        $limit = max(1, (int) config('leakshield.max_files_per_scan', 500));
        $queue = [];
        $skipped = [];
        foreach ($folders as $folder) {
            $listed = $this->guard->listFiles($folder, $limit - count($queue));
            foreach ($listed['files'] as $file) {
                $queue[] = ['folder' => $folder] + $file;
            }
            foreach ($listed['skipped'] as $skip) {
                $skipped[] = ['folder' => $folder] + $skip;
            }
        }

        // Detection Rules set by the DPO: enabled entity types, their minimum scores and context words
        $detectors = Detector::where('is_enabled', true)->get();
        $minScores = $detectors->mapWithKeys(fn (Detector $d) => [$d->entity_type => (float) $d->min_score])->all();
        $context = $detectors->filter(fn (Detector $d) => $d->supports_context && !$d->is_custom && is_array($d->context_words))
            ->mapWithKeys(fn (Detector $d) => [$d->entity_type => array_values($d->context_words)])->all();
        // The DPO's own pattern rules, built by the engine for this scan (no change to the engine's code)
        $custom = Detector::customForEngine();

        $results = [];
        $engineInfo = null;
        if ($queue) {
            try {
                // Steps 2, 3 and 5: text extraction, detection and masking happen inside the engine
                $response = $this->engine->scan(
                    array_map(fn ($item, $i) => ['key' => (string) $i, 'path' => $item['path'], 'ext' => $item['ext']], $queue, array_keys($queue)),
                    $minScores,
                    $context,
                    $custom
                );
                $engineInfo = $response['engine'];
                foreach ($response['files'] as $result) {
                    $results[(string) ($result['key'] ?? '')] = $result;
                }
            } catch (EngineUnavailable $e) {
                return $this->fail($scan, $e->getMessage(), $actor);
            }
        }

        $policies = Policy::enforced()->get();
        $newAlerts = collect();

        try {
            LeakShieldDb::db()->transaction(function () use ($scan, $queue, $skipped, $results, $policies, $engineInfo, $actor, &$newAlerts) {
                $counts = ['scanned' => 0, 'flagged' => 0, 'failed' => 0, 'skipped' => count($skipped), 'findings' => 0, 'alerts' => 0];

                foreach ($skipped as $skip) {
                    ScanFile::create([
                        'scan_id'       => $scan->id,
                        'folder_id'     => $skip['folder']->id,
                        'file_name'     => basename($skip['relative']),
                        'relative_path' => mb_substr($skip['relative'], 0, 500),
                        'path'          => mb_substr(rtrim($skip['folder']->path, '\\/') . DIRECTORY_SEPARATOR . $skip['relative'], 0, 1000),
                        'extension'     => strtolower(pathinfo($skip['relative'], PATHINFO_EXTENSION)),
                        'status'        => 'skipped',
                        'error'         => mb_substr($skip['reason'], 0, 255),
                    ]);
                }

                foreach ($queue as $i => $item) {
                    $result = $results[(string) $i] ?? ['ok' => false, 'error' => 'The engine returned no result for this file.'];
                    $file = $this->storeFile($scan, $item, $result);

                    if ($file->status !== 'scanned') {
                        $counts['failed']++;
                        $this->audit->log('file_failed', "Not scanned: {$file->error}", [
                            'scan_id' => $scan->id, 'file_name' => $file->file_name, 'file_path' => $file->path,
                        ], $actor);

                        continue;
                    }

                    $counts['scanned']++;
                    $counts['findings'] += $file->findings_total;

                    // Step 4: policies; renamed copies are found by SHA-256 in the scan history
                    $matches = $this->evaluator->evaluate($result, $policies, $item['folder']->kind, $this->originalOf($file));
                    foreach ($matches as $match) {
                        [$alert, $isNew] = $this->alerts->raise($match, $file, $item['folder'], $scan);
                        if ($isNew) {
                            $newAlerts->push($alert);
                            $counts['alerts']++;
                        }
                    }
                    if ($matches) {
                        $file->update(['is_flagged' => true]);
                        $counts['flagged']++;
                    }

                    // Step 7: metadata only (name, path, SHA-256, count, time)
                    $this->audit->log('file_scanned', $file->findings_total
                        ? "{$file->findings_total} finding(s) of " . count((array) $file->entity_counts) . ' type(s)' . ($matches ? '; matched ' . count($matches) . ' polic' . (count($matches) === 1 ? 'y' : 'ies') : '')
                        : 'No sensitive data found', [
                        'scan_id'       => $scan->id,
                        'file_name'     => $file->file_name,
                        'file_path'     => $file->path,
                        'sha256'        => $file->sha256,
                        'rule'          => $matches ? implode(', ', array_map(fn ($m) => $m['policy']->name, $matches)) : null,
                        'finding_count' => $file->findings_total,
                    ], $actor);
                }

                $scan->update([
                    'status'         => 'completed',
                    'engine'         => $engineInfo,
                    'files_scanned'  => $counts['scanned'],
                    'files_flagged'  => $counts['flagged'],
                    'files_failed'   => $counts['failed'],
                    'files_skipped'  => $counts['skipped'],
                    'findings_total' => $counts['findings'],
                    'alerts_raised'  => $counts['alerts'],
                    'finished_at'    => now(),
                ]);
            });
        } catch (Throwable $e) {
            Log::error('LeakShield scan failed while saving results', ['scan_id' => $scan->id, 'error' => $e->getMessage()]);

            return $this->fail($scan, 'The results could not be saved: ' . mb_substr($e->getMessage(), 0, 200), $actor);
        }

        Folder::whereIn('id', $folders->pluck('id'))->update(['last_scanned_at' => now()]);
        $scan->refresh();

        $this->audit->log('scan_completed', "Scan #{$scan->id} completed: {$scan->files_scanned} file(s) scanned, {$scan->files_flagged} flagged, {$scan->findings_total} finding(s), {$scan->alerts_raised} new alert(s)" . ($scan->files_failed ? ", {$scan->files_failed} not readable" : ''), [
            'scan_id'       => $scan->id,
            'finding_count' => $scan->findings_total,
        ], $actor);

        // Step 6: dashboard and email alerts (after the results are saved)
        try {
            $this->alerts->notify($scan, $newAlerts->each(fn (Alert $a) => $a->loadMissing('folder')));
        } catch (Throwable $e) {
            Log::error('LeakShield alert notification failed', ['scan_id' => $scan->id, 'error' => $e->getMessage()]);
        }

        return $scan;
    }

    /** @param  array<string, mixed>  $result */
    private function storeFile(Scan $scan, array $item, array $result): ScanFile
    {
        $ok = (bool) ($result['ok'] ?? false);
        $counts = array_map('intval', (array) ($result['entity_counts'] ?? []));
        ksort($counts);
        $file = ScanFile::create([
            'scan_id'        => $scan->id,
            'folder_id'      => $item['folder']->id,
            'file_name'      => mb_substr($item['name'], 0, 255),
            'relative_path'  => mb_substr($item['relative'], 0, 500),
            'path'           => mb_substr($item['path'], 0, 1000),
            'extension'      => mb_substr($item['ext'], 0, 10),
            'size_bytes'     => (int) ($result['size'] ?? $item['size']),
            'sha256'         => isset($result['sha256']) && preg_match('/^[0-9a-f]{64}$/', (string) $result['sha256']) ? $result['sha256'] : null,
            'status'         => $ok ? 'scanned' : 'failed',
            'error'          => $ok ? null : mb_substr((string) ($result['error'] ?? 'Not readable'), 0, 255),
            'records'        => (int) ($result['records'] ?? 0),
            'findings_total' => (int) ($result['findings_total'] ?? 0),
            'entity_counts'  => $ok ? $counts : null,
            'max_scores'     => $ok ? (array) ($result['max_scores'] ?? []) : null,
            'truncated'      => (bool) ($result['truncated'] ?? false),
            'note'           => isset($result['note']) ? mb_substr((string) $result['note'], 0, 255) : null,
        ]);

        if ($ok && !empty($result['findings'])) {
            $rows = array_map(fn (array $f) => [
                'scan_file_id'    => $file->id,
                'entity_type'     => mb_substr((string) ($f['entity_type'] ?? ''), 0, 40),
                'masked_value'    => mb_substr((string) ($f['masked'] ?? '***'), 0, 100),
                'score'           => round((float) ($f['score'] ?? 0), 2),
                'location'        => mb_substr((string) ($f['location'] ?? ''), 0, 100),
                'method'          => mb_substr((string) ($f['method'] ?? 'pattern'), 0, 12),
                'context_boosted' => (bool) ($f['context'] ?? false),
            ], array_slice((array) $result['findings'], 0, (int) config('leakshield.max_findings_per_file', 500)));
            foreach (array_chunk($rows, 200) as $chunk) {
                Finding::insert($chunk);
            }
        }

        return $file;
    }

    /**
     * The first file ever seen with this content, when it was at another path: this file is then a copy of it
     * (Detection Technique 6: renamed copies identified by SHA-256).
     *
     * @return array{file_name: string, folder: ?string}|null
     */
    private function originalOf(ScanFile $file): ?array
    {
        if (!$file->sha256 || $file->findings_total === 0) {
            return null;
        }
        $first = ScanFile::with('folder')->where('sha256', $file->sha256)->where('status', 'scanned')->orderBy('id')->first();
        if (!$first || $this->samePath($first->path, $file->path)) {
            return null;
        }

        return ['file_name' => $first->file_name, 'folder' => $first->folder?->name];
    }

    private function samePath(string $a, string $b): bool
    {
        $norm = fn (string $p) => str_replace('\\', '/', PHP_OS_FAMILY === 'Windows' ? strtolower($p) : $p);

        return $norm($a) === $norm($b);
    }

    private function fail(Scan $scan, string $message, ?User $actor): Scan
    {
        $scan->update(['status' => 'failed', 'error' => mb_substr($message, 0, 500), 'finished_at' => now()]);
        $this->audit->log('scan_failed', "Scan #{$scan->id} failed: {$message}", ['scan_id' => $scan->id], $actor);

        return $scan;
    }
}

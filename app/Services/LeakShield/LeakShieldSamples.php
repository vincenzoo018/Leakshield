<?php

namespace App\Services\LeakShield;

use App\Models\LeakShield\Folder;
use App\Models\User;
use Illuminate\Support\Facades\Process;
use RuntimeException;
use Throwable;

/**
 * The demo approved folders and their synthetic test files (Faker, en_PH; leakshield/generate_samples.py).
 * No real personal records are ever used: LeakShield is demonstrated only on these files.
 */
class LeakShieldSamples
{
    /** folder => [name, kind, description] */
    public const FOLDERS = [
        'intake'   => ['Receiving Office intake', 'internal', 'Applicant lists and request letters filed at the Receiving Office (synthetic).'],
        'hr'       => ['City HRMO records', 'internal', 'Employee 201 files and payroll summaries (synthetic).'],
        'shared'   => ['Shared drive', 'shared', 'Files shared across offices: personal data here is an exfiltration indicator (synthetic).'],
        'outgoing' => ['For release (outgoing)', 'outgoing', 'Files about to leave the office, e.g. release batches and advisories (synthetic).'],
    ];

    public function __construct(protected AuditLogger $audit) {}

    public function root(): string
    {
        return (string) config('leakshield.sample_root');
    }

    /** Registers the four demo folders (creating the directories) if they are not registered yet. */
    public function ensureFolders(?User $actor = null): int
    {
        $created = 0;
        $schedules = ['intake' => 'daily', 'hr' => 'weekly', 'shared' => 'hourly', 'outgoing' => 'hourly'];
        foreach (self::FOLDERS as $dir => [$name, $kind, $description]) {
            $path = $this->root() . DIRECTORY_SEPARATOR . $dir;
            if (!is_dir($path)) {
                @mkdir($path, 0775, true);
            }
            $real = realpath($path) ?: $path;
            if (Folder::where('path', $real)->exists()) {
                continue;
            }
            Folder::create([
                'name'               => $name,
                'path'               => $real,
                'kind'               => $kind,
                'allowed_extensions' => config('leakshield.default_extensions'),
                'recursive'          => true,
                'schedule'           => $schedules[$dir],
                'is_active'          => true,
                'description'        => $description,
                'created_by'         => $actor?->id,
            ]);
            $created++;
        }

        return $created;
    }

    /**
     * Writes the synthetic files with the engine's Python (Faker). Existing files are kept unless $force.
     *
     * @return array{written: string[], skipped: string[], files: array<int, array{path: string, bytes: int}>}
     */
    public function generate(?User $actor = null, bool $force = false): array
    {
        $this->ensureFolders($actor);
        $script = (string) config('leakshield.engine.samples');

        try {
            $result = Process::timeout(180)->env(['PYTHONIOENCODING' => 'utf-8', 'PYTHONUTF8' => '1'])
                ->run(array_values(array_filter([(string) config('leakshield.engine.python'), $script, '--out', $this->root(), $force ? '--force' : null])));
        } catch (Throwable $e) {
            throw new RuntimeException('The sample generator could not be started: ' . mb_substr($e->getMessage(), 0, 200));
        }

        $decoded = json_decode(trim($result->output()), true);
        if (!$result->successful() || !is_array($decoded) || !($decoded['ok'] ?? false)) {
            $hint = str_contains($result->errorOutput(), 'ModuleNotFoundError')
                ? ' Install the engine first: pip install -r leakshield/requirements.txt.'
                : '';
            throw new RuntimeException('The synthetic test files could not be generated (exit code ' . $result->exitCode() . ').' . $hint);
        }

        $written = array_map(fn ($p) => str_replace('\\', '/', $p), (array) ($decoded['written'] ?? []));
        $this->audit->log('samples_generated', count($written) . ' synthetic (Faker) test file(s) written to the demo folders' . ($force ? ' (replaced)' : ''), [
            'file_path'     => $this->root(),
            'finding_count' => count($written),
        ], $actor);

        return [
            'written' => $written,
            'skipped' => array_map(fn ($p) => str_replace('\\', '/', $p), (array) ($decoded['skipped'] ?? [])),
            'files'   => (array) ($decoded['files'] ?? []),
        ];
    }
}

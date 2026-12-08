<?php

namespace App\Services\LeakShield;

use App\Models\LeakShield\Alert;
use App\Models\LeakShield\Detector;
use App\Models\LeakShield\Finding;
use App\Models\LeakShield\Folder;
use App\Models\LeakShield\Policy;
use App\Models\LeakShield\ScanFile;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Masked reports (System Flow step 8): policy-match alerts or scan results, filtered and grouped by severity, rule
 * type (policy), file type and time period. Exports (CSV here, PDF in the browser) hold counts, metadata and masked
 * examples only.
 */
class LeakShieldReports
{
    public const KINDS = ['alerts' => 'Policy-match alerts', 'files' => 'Scan results (files)'];

    public const PERIODS = ['day' => 'Day', 'week' => 'Week', 'month' => 'Month'];

    public function __construct(protected AuditLogger $audit) {}

    /** @return array<string, mixed> */
    public function filters(array $query): array
    {
        $date = fn ($v) => is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) ? $v : null;

        return [
            'kind'      => array_key_exists($query['kind'] ?? '', self::KINDS) ? $query['kind'] : 'alerts',
            'from'      => $date($query['from'] ?? null) ?? now(config('arta.timezone'))->subDays(29)->format('Y-m-d'),
            'to'        => $date($query['to'] ?? null) ?? now(config('arta.timezone'))->format('Y-m-d'),
            'severity'  => array_key_exists($query['severity'] ?? '', Policy::SEVERITIES) ? $query['severity'] : null,
            'status'    => array_key_exists($query['status'] ?? '', Alert::STATUSES) ? $query['status'] : null,
            'policy'    => is_numeric($query['policy'] ?? null) ? (int) $query['policy'] : null,
            'folder'    => is_numeric($query['folder'] ?? null) ? (int) $query['folder'] : null,
            'extension' => is_string($query['extension'] ?? null) && preg_match('/^[a-z0-9]{1,10}$/', $query['extension']) ? $query['extension'] : null,
            'period'    => array_key_exists($query['period'] ?? '', self::PERIODS) ? $query['period'] : 'day',
        ];
    }

    /** @return array<string, mixed> */
    public function build(array $filters): array
    {
        $labels = Detector::labels();

        return $filters['kind'] === 'files' ? $this->files($filters, $labels) : $this->alerts($filters, $labels);
    }

    public function options(): array
    {
        return [
            'kinds'      => collect(self::KINDS)->map(fn ($l, $k) => ['value' => $k, 'label' => $l])->values(),
            'periods'    => collect(self::PERIODS)->map(fn ($l, $k) => ['value' => $k, 'label' => $l])->values(),
            'severities' => collect(Policy::SEVERITIES)->map(fn ($l, $k) => ['value' => $k, 'label' => $l])->values(),
            'statuses'   => collect(Alert::STATUSES)->map(fn ($l, $k) => ['value' => $k, 'label' => $l])->values(),
            'policies'   => Policy::orderBy('name')->get(['id', 'name'])->map(fn ($p) => ['value' => (string) $p->id, 'label' => $p->name])->values(),
            'folders'    => Folder::orderBy('name')->get(['id', 'name'])->map(fn ($f) => ['value' => (string) $f->id, 'label' => $f->name])->values(),
            'extensions' => collect((array) config('leakshield.supported_extensions'))->map(fn ($e) => ['value' => $e, 'label' => strtoupper($e)])->values(),
        ];
    }

    // ── Alerts ─────────────────────────────────────────────────────────────────────────────────────────────────

    private function alertQuery(array $f): Builder
    {
        [$from, $to] = $this->range($f);

        return Alert::with(['folder', 'reviewer'])
            ->whereBetween('first_seen_at', [$from, $to])
            ->when($f['severity'], fn ($q, $v) => $q->where('severity', $v))
            ->when($f['status'], fn ($q, $v) => $q->where('status', $v))
            ->when($f['policy'], fn ($q, $v) => $q->where('policy_id', $v))
            ->when($f['folder'], fn ($q, $v) => $q->where('folder_id', $v))
            ->when($f['extension'], fn ($q, $v) => $q->where('extension', $v))
            ->orderByDesc('first_seen_at');
    }

    private function alerts(array $f, array $labels): array
    {
        $alerts = $this->alertQuery($f)->limit(2000)->get();
        $examples = $this->maskedExamples($alerts->pluck('scan_file_id')->filter()->unique()->all(), $alerts);

        return [
            'kind'    => 'alerts',
            'total'   => $alerts->count(),
            'matches' => (int) $alerts->sum('match_count'),
            'groups'  => [
                // High, Medium, Low (severity order, not by count)
                'severity'  => collect($this->group($alerts, fn (Alert $a) => Policy::SEVERITIES[$a->severity] ?? $a->severity, fn (Alert $a) => $a->severity))
                    ->sortByDesc(fn ($g) => Policy::SEVERITY_RANK[$g['key']] ?? 0)->values()->all(),
                'policy'    => $this->group($alerts, fn (Alert $a) => $a->policy_name),
                'file_type' => $this->group($alerts, fn (Alert $a) => strtoupper($a->extension)),
                'period'    => $this->group($alerts, fn (Alert $a) => $this->periodLabel($a->first_seen_at, $f['period']), null, false),
                'status'    => $this->group($alerts, fn (Alert $a) => Alert::STATUSES[$a->status] ?? $a->status),
            ],
            'rows' => $alerts->map(fn (Alert $a) => LeakShieldPresenter::alert($a, $labels) + [
                'masked_examples' => $examples[$a->id] ?? [],
            ])->values()->all(),
        ];
    }

    /**
     * Up to three masked examples per alert, of the alert's own entity types (e.g. "09XX-XXX-4521")
     *
     * @return array<int, string[]>
     */
    private function maskedExamples(array $scanFileIds, Collection $alerts): array
    {
        if (!$scanFileIds) {
            return [];
        }
        $byFile = Finding::whereIn('scan_file_id', $scanFileIds)->orderBy('id')->get(['scan_file_id', 'entity_type', 'masked_value'])->groupBy('scan_file_id');
        $out = [];
        foreach ($alerts as $alert) {
            $types = array_keys((array) $alert->entity_counts);
            $out[$alert->id] = collect($byFile[$alert->scan_file_id] ?? [])
                ->filter(fn ($f) => in_array($f->entity_type, $types, true))
                ->unique('masked_value')->take(3)->pluck('masked_value')->values()->all();
        }

        return $out;
    }

    // ── Scan results ───────────────────────────────────────────────────────────────────────────────────────────

    private function files(array $f, array $labels): array
    {
        [$from, $to] = $this->range($f);
        $files = ScanFile::with('folder')
            ->where('status', 'scanned')
            ->whereBetween('created_at', [$from, $to])
            ->when($f['folder'], fn ($q, $v) => $q->where('folder_id', $v))
            ->when($f['extension'], fn ($q, $v) => $q->where('extension', $v))
            ->orderByDesc('id')->limit(2000)->get();

        $types = [];
        foreach ($files as $file) {
            foreach ((array) $file->entity_counts as $type => $n) {
                $types[$labels[$type] ?? $type] = ($types[$labels[$type] ?? $type] ?? 0) + (int) $n;
            }
        }
        arsort($types);

        return [
            'kind'    => 'files',
            'total'   => $files->count(),
            'matches' => (int) $files->sum('findings_total'),
            'flagged' => $files->where('is_flagged', true)->count(),
            'groups'  => [
                'file_type' => $this->group($files, fn (ScanFile $s) => strtoupper($s->extension)),
                'period'    => $this->group($files, fn (ScanFile $s) => $this->periodLabel($s->created_at, $f['period']), null, false),
                'folder'    => $this->group($files, fn (ScanFile $s) => $s->folder?->name ?? 'Removed folder'),
                'data_type' => collect($types)->map(fn ($n, $label) => ['label' => $label, 'key' => $label, 'count' => $n])->values()->all(),
            ],
            'rows' => $files->map(fn (ScanFile $s) => LeakShieldPresenter::scanFile($s, $labels) + ['scanned_at' => $s->created_at?->toIso8601String()])->values()->all(),
        ];
    }

    // ── Export ─────────────────────────────────────────────────────────────────────────────────────────────────

    public function exportCsv(array $filters, User $actor): StreamedResponse
    {
        [$header, $rows, $report] = $this->csv($filters);

        $this->logExport($filters, 'CSV', $report['total'], $actor);
        $filename = 'leakshield-' . $report['kind'] . '-report-' . $filters['from'] . '-to-' . $filters['to'] . '.csv';

        return response()->streamDownload(fn () => $this->writeCsv(fopen('php://output', 'w'), $header, $rows), $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** Saves the masked CSV to a file (the scheduler's weekly exports); returns the number of rows */
    public function saveCsv(array $filters, string $path): int
    {
        [$header, $rows] = $this->csv($filters);
        $this->writeCsv(fopen($path, 'w'), $header, $rows);

        return count($rows);
    }

    /** @param resource $out */
    private function writeCsv($out, array $header, array $rows): void
    {
        fwrite($out, "\xEF\xBB\xBF"); // UTF-8 BOM so Excel keeps accents
        fputcsv($out, $header);
        foreach ($rows as $row) {
            // Cells starting with = + - @ are written as text, so a file name cannot run as a spreadsheet formula
            fputcsv($out, array_map(fn ($v) => is_string($v) && preg_match('/^[=+\-@]/', $v) ? "'" . $v : $v, $row));
        }
        fclose($out);
    }

    /** @return array{0: string[], 1: array<int, array<int, mixed>>, 2: array<string, mixed>} header, rows, report */
    private function csv(array $filters): array
    {
        $report = $this->build($filters);
        $tz = config('arta.timezone', 'Asia/Manila');
        $time = fn (?string $iso) => $iso ? Carbon::parse($iso)->setTimezone($tz)->format('Y-m-d H:i') : '';
        $counts = fn (array $c) => implode('; ', array_map(fn ($x) => "{$x['label']}: {$x['count']}", $c));

        if ($report['kind'] === 'files') {
            $header = ['Scan', 'Scanned at', 'File name', 'Path', 'Folder', 'File type', 'Size (bytes)', 'SHA-256', 'Records', 'Findings', 'Detected data types (counts)', 'Flagged'];
            $rows = array_map(fn ($r) => [
                $r['scan_id'], $time($r['scanned_at']), $r['file_name'], $r['path'], $r['folder']['name'] ?? '', strtoupper($r['extension']),
                $r['size_bytes'], $r['sha256'], $r['records'], $r['findings_total'], $counts($r['entity_counts']), $r['is_flagged'] ? 'Yes' : 'No',
            ], $report['rows']);
        } else {
            $header = ['Alert', 'First seen', 'Last seen', 'Severity', 'Status', 'Policy', 'File name', 'Path', 'Folder', 'File type', 'SHA-256', 'Matches', 'Detected data types (counts)', 'Masked examples', 'Reason', 'Reviewed by', 'Reviewed at'];
            $rows = array_map(fn ($r) => [
                $r['id'], $time($r['first_seen_at']), $time($r['last_seen_at']), ucfirst($r['severity']), $r['status_label'], $r['policy_name'],
                $r['file_name'], $r['file_path'], $r['folder']['name'] ?? '', strtoupper($r['extension']), $r['sha256'], $r['match_count'],
                $counts($r['entity_counts']), implode(', ', $r['masked_examples']), $r['reason'], $r['reviewer'] ?? '', $time($r['reviewed_at']),
            ], $report['rows']);
        }

        return [$header, $rows, $report];
    }

    public function logExport(array $filters, string $format, int $rows, ?User $actor): void
    {
        $this->audit->log('report_exported', "{$format} export of the " . strtolower(self::KINDS[$filters['kind']]) . " report, {$filters['from']} to {$filters['to']} ({$rows} rows, masked)", [
            'finding_count' => $rows,
        ], $actor);
    }

    // ── Helpers ────────────────────────────────────────────────────────────────────────────────────────────────

    /** @return array{0: Carbon, 1: Carbon} UTC bounds of the office-time date range */
    private function range(array $f): array
    {
        $tz = config('arta.timezone', 'Asia/Manila');

        return [
            Carbon::parse($f['from'], $tz)->startOfDay()->utc(),
            Carbon::parse($f['to'], $tz)->endOfDay()->utc(),
        ];
    }

    private function periodLabel(?\Carbon\CarbonInterface $time, string $period): string
    {
        if (!$time) {
            return '—';
        }
        $local = $time->copy()->setTimezone(config('arta.timezone', 'Asia/Manila'));

        return match ($period) {
            'week'  => 'Week of ' . $local->startOfWeek()->format('M j, Y'),
            'month' => $local->format('F Y'),
            default => $local->format('M j, Y'),
        };
    }

    /** @return array<int, array{label: string, key: string, count: int}> */
    private function group(Collection $items, callable $label, ?callable $key = null, bool $byCount = true): array
    {
        $groups = [];
        foreach ($items as $item) {
            $l = (string) $label($item);
            $groups[$l] ??= ['label' => $l, 'key' => $key ? (string) $key($item) : $l, 'count' => 0];
            $groups[$l]['count']++;
        }
        $groups = array_values($groups);
        if ($byCount) {
            usort($groups, fn ($a, $b) => $b['count'] <=> $a['count']);
        }

        return $groups;
    }
}

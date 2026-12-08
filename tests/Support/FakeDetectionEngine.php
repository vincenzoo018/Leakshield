<?php

namespace Tests\Support;

use App\Contracts\LeakShield\DetectionEngine;

/**
 * Stands in for Presidio: reads each file like the engine would and reports masked findings. Lines with "0917-"
 * count as PH_MOBILE, lines with "@" as EMAIL_ADDRESS, "TIN:" as PH_TIN.
 */
class FakeDetectionEngine implements DetectionEngine
{
    public array $lastMinScores = [];
    public array $lastContext = [];
    public array $lastCustom = [];

    public function scan(array $files, array $minScores, array $context = [], array $custom = []): array
    {
        $this->lastMinScores = $minScores;
        $this->lastContext = $context;
        $this->lastCustom = $custom;
        $results = [];

        foreach ($files as $file) {
            $lines = preg_split('/\R/', (string) file_get_contents($file['path']));
            $findings = [];
            $counts = [];
            $records = [];
            foreach ($lines as $index => $line) {
                $hits = [];
                if (isset($minScores['PH_MOBILE']) && preg_match('/0917-\d{3}-(\d{4})/', $line, $m)) {
                    $hits[] = ['PH_MOBILE', '09XX-XXX-' . $m[1]];
                }
                if (isset($minScores['EMAIL_ADDRESS']) && str_contains($line, '@')) {
                    $hits[] = ['EMAIL_ADDRESS', substr($line, strrpos($line, ',') + 1, 1) . '***@e***.com'];
                }
                if (isset($minScores['PH_TIN']) && str_contains($line, 'TIN:')) {
                    $hits[] = ['PH_TIN', 'XXX-XXX-789'];
                }
                // The DPO's custom pattern rules
                foreach ($custom as $rule) {
                    if (isset($minScores[$rule['entity']]) && preg_match('~' . $rule['regex'] . '~', $line)) {
                        $hits[] = [$rule['entity'], 'XXX-XXXX'];
                    }
                }
                foreach ($hits as [$type, $masked]) {
                    $counts[$type] = ($counts[$type] ?? 0) + 1;
                    $records[$type][] = $index;
                    $findings[] = ['entity_type' => $type, 'masked' => $masked, 'score' => 0.85, 'record' => $index, 'location' => 'Row ' . ($index + 1), 'method' => 'pattern', 'context' => true];
                }
            }

            $results[] = [
                'key' => $file['key'], 'ok' => true, 'error' => null, 'sha256' => hash_file('sha256', $file['path']),
                'size' => filesize($file['path']), 'records' => count($lines), 'chars' => 0, 'truncated' => false, 'note' => null,
                'findings' => $findings, 'findings_total' => array_sum($counts), 'entity_counts' => $counts,
                'entity_records' => $records, 'max_scores' => array_map(fn () => 0.85, $counts),
            ];
        }

        return ['engine' => ['name' => 'Fake engine'], 'files' => $results];
    }

    public function health(): array
    {
        return ['ok' => true, 'engine' => ['name' => 'Fake engine']];
    }
}

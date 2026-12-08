<?php

namespace App\Services\LeakShield;

use App\Models\LeakShield\Policy;

/**
 * Policy rule matching (Detection Technique 5) for one scanned file. Pure logic: the counts come from the engine,
 * the policies from the DPO, and the "original" from the scan history (for renamed copies).
 */
class PolicyEvaluator
{
    /**
     * @param  array{entity_counts?: array<string, int>, entity_records?: array<string, int[]>}  $file
     * @param  iterable<Policy>  $policies  enforced policies (enabled and approved)
     * @param  array{file_name: string, folder: ?string}|null  $original  first-seen file with the same SHA-256 at another path
     * @return array<int, array{policy: Policy, count: int, entity_counts: array<string, int>, reason: string}>
     */
    public function evaluate(array $file, iterable $policies, ?string $folderKind, ?array $original = null): array
    {
        $matches = [];
        $allCounts = array_map('intval', (array) ($file['entity_counts'] ?? []));
        $allRecords = (array) ($file['entity_records'] ?? []);

        foreach ($policies as $policy) {
            if (!$policy->appliesToFolderKind($folderKind)) {
                continue;
            }

            $types = (array) $policy->entity_types;
            $counts = array_filter(array_intersect_key($allCounts, array_flip($types)));
            $total = array_sum($counts);
            $threshold = max(1, (int) $policy->threshold);
            $where = $folderKind && !empty($policy->folder_kinds)
                ? ' in ' . (in_array($folderKind[0], ['a', 'e', 'i', 'o', 'u'], true) ? 'an' : 'a') . " {$folderKind} folder"
                : '';

            $match = match ($policy->match_type) {
                'record_count' => (function () use ($types, $allRecords, $threshold) {
                    $records = [];
                    foreach ($types as $type) {
                        foreach ((array) ($allRecords[$type] ?? []) as $index) {
                            $records[(int) $index] = true;
                        }
                    }
                    $n = count($records);

                    return $n >= $threshold ? [$n, "{$n} personal records in one file (policy: {$threshold} or more)"] : null;
                })(),
                'renamed_copy' => $original && $total >= $threshold
                    ? [$total, "Same SHA-256 as {$original['file_name']}" . ($original['folder'] ? " first seen in {$original['folder']}" : '') . " ({$total} findings)"]
                    : null,
                default => $total >= $threshold
                    ? [$total, "{$total} finding" . ($total === 1 ? '' : 's') . "{$where} (policy: {$threshold} or more)"]
                    : null,
            };

            if ($match) {
                ksort($counts);
                $matches[] = ['policy' => $policy, 'count' => $match[0], 'entity_counts' => $counts, 'reason' => mb_substr($match[1], 0, 255)];
            }
        }

        return $matches;
    }
}

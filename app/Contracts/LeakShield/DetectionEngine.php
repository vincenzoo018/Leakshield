<?php

namespace App\Contracts\LeakShield;

/**
 * The sensitive-data detection engine (Microsoft Presidio in production, a fake in tests).
 *
 * A result for each file holds only masked values, counts and metadata:
 *   key, ok, error, sha256, size, records, chars, truncated, note, findings_total,
 *   entity_counts {TYPE: n}, entity_records {TYPE: [record indexes]}, max_scores {TYPE: score},
 *   findings [{entity_type, masked, score, record, location, method, context}]
 */
interface DetectionEngine
{
    /**
     * @param  array<int, array{key: string, path: string, ext: string}>  $files
     * @param  array<string, float>  $minScores  enabled entity type => minimum confidence
     * @param  array<string, string[]>  $context  entity type => context words
     * @param  array<int, array{entity: string, regex: string, score: float, context: string[], mask: string}>  $custom
     *         the DPO's custom pattern rules
     * @return array{engine: array<string, mixed>, files: array<int, array<string, mixed>>}
     *         (engine.warnings lists custom rules that could not be used)
     *
     * @throws \App\Services\LeakShield\EngineUnavailable when the engine cannot run at all
     */
    public function scan(array $files, array $minScores, array $context = [], array $custom = []): array;

    /** @return array{ok: bool, error?: string, engine?: array<string, mixed>, entities?: string[], load_seconds?: float} */
    public function health(): array;
}

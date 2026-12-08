<?php

namespace App\Services\LeakShield;

use App\Contracts\LeakShield\DetectionEngine;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Throwable;

/**
 * Runs the Python engine (leakshield/scan.py: Presidio Analyzer + Anonymizer with spaCy) once per scan. The request
 * goes in on stdin and the masked result comes back as JSON on stdout. stderr (library warnings) is only logged.
 */
class PresidioEngine implements DetectionEngine
{
    public function scan(array $files, array $minScores, array $context = [], array $custom = []): array
    {
        $payload = json_encode([
            'model'        => config('leakshield.engine.spacy_model'),
            'files'        => array_values($files),
            'entities'     => (object) $minScores,
            'context'      => (object) $context,
            'custom'       => array_values($custom),
            'max_chars'    => (int) config('leakshield.max_chars_per_file'),
            'max_findings' => (int) config('leakshield.max_findings_per_file'),
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);

        $response = $this->run([], $payload, (int) config('leakshield.engine.timeout', 600));
        if (!isset($response['files']) || !is_array($response['files'])) {
            throw new EngineUnavailable('The detection engine returned an unexpected response.');
        }

        return ['engine' => (array) ($response['engine'] ?? []), 'files' => $response['files']];
    }

    public function health(): array
    {
        try {
            return $this->run(['--health'], null, 120);
        } catch (EngineUnavailable $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }

    /** @return array<string, mixed> */
    private function run(array $arguments, ?string $input, int $timeout): array
    {
        $python = (string) config('leakshield.engine.python');
        $script = (string) config('leakshield.engine.script');
        if (!is_file($script)) {
            throw new EngineUnavailable("The engine script is missing ({$script}).");
        }

        try {
            $process = Process::timeout($timeout)
                ->env([
                    'LEAKSHIELD_SPACY_MODEL' => (string) config('leakshield.engine.spacy_model'),
                    'PYTHONIOENCODING'       => 'utf-8',
                    'PYTHONUTF8'             => '1',
                ])
                ->path(dirname($script));
            if ($input !== null) {
                $process = $process->input($input);
            }
            $result = $process->run([$python, $script, ...$arguments]);
        } catch (Throwable $e) {
            throw new EngineUnavailable(
                str_contains(strtolower($e->getMessage()), 'timed out') || str_contains(strtolower($e->getMessage()), 'timeout')
                    ? "The detection engine did not finish within {$timeout} seconds."
                    : 'The detection engine could not be started: ' . mb_substr($e->getMessage(), 0, 200)
            );
        }

        $decoded = json_decode(trim($result->output()), true);
        if ($result->errorOutput() !== '') {
            Log::debug('LeakShield engine stderr', ['stderr' => mb_substr($result->errorOutput(), -2000)]);
        }

        if (!is_array($decoded)) {
            $hint = $result->exitCode() === 9009 || str_contains($result->errorOutput(), 'not recognized') || str_contains($result->errorOutput(), 'No such file')
                ? " Python was not found at \"{$python}\"; set LEAKSHIELD_PYTHON or create leakshield/.venv."
                : (str_contains($result->errorOutput(), 'ModuleNotFoundError')
                    ? ' Presidio is not installed for this Python: pip install -r leakshield/requirements.txt.'
                    : '');

            throw new EngineUnavailable('The detection engine did not run (exit code ' . $result->exitCode() . ').' . $hint);
        }
        if (($decoded['ok'] ?? false) !== true) {
            throw new EngineUnavailable((string) ($decoded['error'] ?? 'The detection engine reported an error.'));
        }

        return $decoded;
    }
}

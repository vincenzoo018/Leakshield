<?php

namespace App\Console\Commands;

use App\Contracts\LeakShield\DetectionEngine;
use Illuminate\Console\Command;

class LeakShieldHealthCommand extends Command
{
    protected $signature = 'leakshield:health';

    protected $description = 'Check that the LeakShield detection engine (Python, Presidio, spaCy) runs';

    public function handle(DetectionEngine $engine): int
    {
        $this->line('Python: ' . config('leakshield.engine.python'));
        $health = $engine->health();

        if (!($health['ok'] ?? false)) {
            $this->error((string) ($health['error'] ?? 'The engine did not start.'));

            return self::FAILURE;
        }

        $info = (array) ($health['engine'] ?? []);
        $this->info('LeakShield engine is ready.');
        $this->table(['Component', 'Version'], [
            ['Python', $info['python'] ?? '?'],
            ['presidio-analyzer', $info['presidio_analyzer'] ?? '?'],
            ['presidio-anonymizer', $info['presidio_anonymizer'] ?? '?'],
            ['spaCy', $info['spacy'] ?? '?'],
            ['spaCy model', ($info['model'] ?? '?') . ' ' . ($info['model_version'] ?? '')],
        ]);
        $this->line('Load time: ' . ($health['load_seconds'] ?? '?') . ' s');

        return self::SUCCESS;
    }
}

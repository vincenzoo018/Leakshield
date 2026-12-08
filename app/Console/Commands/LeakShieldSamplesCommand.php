<?php

namespace App\Console\Commands;

use App\Services\LeakShield\LeakShieldSamples;
use Illuminate\Console\Command;
use RuntimeException;

class LeakShieldSamplesCommand extends Command
{
    protected $signature = 'leakshield:samples {--force : Replace existing sample files}';

    protected $description = 'Register the LeakShield demo folders and fill them with synthetic (Faker) test files';

    public function handle(LeakShieldSamples $samples): int
    {
        $created = $samples->ensureFolders();
        if ($created) {
            $this->info("{$created} demo folder(s) registered under {$samples->root()}.");
        }

        try {
            $result = $samples->generate(null, (bool) $this->option('force'));
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info(count($result['written']) . ' file(s) written, ' . count($result['skipped']) . ' already present.');
        $this->table(['File', 'Bytes'], array_map(fn ($f) => [$f['path'], $f['bytes']], $result['files']));

        return self::SUCCESS;
    }
}

<?php

namespace App\Console\Commands;

use App\Models\LeakShield\Setting;
use App\Services\LeakShield\LeakShieldDatabase;
use Illuminate\Console\Command;
use Throwable;

/** Daily by the scheduler (`--scheduled`, skipped when turned off in Settings), or on demand. */
class LeakShieldBackupCommand extends Command
{
    protected $signature = 'leakshield:backup {--scheduled : Run only when daily backups are on in LeakShield settings}';

    protected $description = 'Back up LeakShield\'s metadata database (storage/app/leakshield/backups)';

    public function handle(LeakShieldDatabase $database): int
    {
        if ($this->option('scheduled') && !Setting::flag('backups_enabled')) {
            $this->line('Daily backups are turned off in LeakShield settings.');

            return self::SUCCESS;
        }

        try {
            $path = $database->backup();
        } catch (Throwable $e) {
            $this->error('Backup failed: ' . $e->getMessage());

            return self::FAILURE;
        }
        $this->info('Backup written: ' . $path);

        return self::SUCCESS;
    }
}

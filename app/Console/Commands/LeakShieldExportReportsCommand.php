<?php

namespace App\Console\Commands;

use App\Models\LeakShield\Setting;
use App\Services\LeakShield\LeakShieldDatabase;
use Illuminate\Console\Command;

/** Weekly by the scheduler (`--scheduled`, skipped when turned off in Settings), or on demand. */
class LeakShieldExportReportsCommand extends Command
{
    protected $signature = 'leakshield:export-reports {--scheduled : Run only when scheduled exports are on in LeakShield settings}';

    protected $description = 'Save masked CSV reports of the last 7 days (alerts and scan results) on the server';

    public function handle(LeakShieldDatabase $database): int
    {
        if ($this->option('scheduled') && !Setting::flag('scheduled_reports_enabled')) {
            $this->line('Scheduled report exports are turned off in LeakShield settings.');

            return self::SUCCESS;
        }

        foreach ($database->exportReports() as $name) {
            $this->info('Saved ' . $name);
        }

        return self::SUCCESS;
    }
}

<?php

namespace App\Console\Commands;

use App\Models\LeakShield\Folder;
use App\Models\LeakShield\Scan;
use App\Models\LeakShield\Setting;
use App\Services\LeakShield\ScanService;
use Illuminate\Console\Command;
use RuntimeException;

/**
 * Scheduled LeakShield scans (routes/console.php runs `leakshield:scan --due`): the approved folders whose hourly /
 * daily / weekly schedule is due are scanned together, and scan history older than the retention period is pruned.
 */
class LeakShieldScanCommand extends Command
{
    protected $signature = 'leakshield:scan
        {--folder=* : Approved folder IDs to scan (default: every active folder)}
        {--due : Only folders whose schedule is due (what the scheduler runs)}';

    protected $description = 'Scan approved LeakShield folders for sensitive personal data';

    public function handle(ScanService $scanner): int
    {
        if ($this->option('due')) {
            $this->prune();
            if (!Setting::flag('scheduled_scans_enabled')) {
                $this->line('Scheduled scans are turned off in LeakShield settings.');

                return self::SUCCESS;
            }
            $folders = Folder::where('is_active', true)->orderBy('id')->get()->filter(fn (Folder $f) => $f->isDue())->values();
        } else {
            $ids = array_filter(array_map('intval', (array) $this->option('folder')));
            $folders = Folder::where('is_active', true)->when($ids, fn ($q) => $q->whereIn('id', $ids))->orderBy('id')->get();
        }

        if ($folders->isEmpty()) {
            $this->line('No approved folder to scan.');

            return self::SUCCESS;
        }

        try {
            $scan = $scanner->run($folders, null, $this->option('due') ? 'scheduled' : 'on_demand');
        } catch (RuntimeException $e) {
            $this->warn($e->getMessage());

            return self::SUCCESS;
        }

        if ($scan->status !== 'completed') {
            $this->error("Scan #{$scan->id} failed: {$scan->error}");

            return self::FAILURE;
        }

        $this->info("Scan #{$scan->id}: {$scan->files_scanned} file(s) scanned, {$scan->files_flagged} flagged, {$scan->findings_total} finding(s), {$scan->alerts_raised} new alert(s).");

        return self::SUCCESS;
    }

    /** Scan history (and its masked findings) older than the retention period; alerts and the audit log are kept */
    private function prune(): void
    {
        $days = max(7, (int) Setting::get('retention_days'));
        $old = Scan::where('started_at', '<', now()->subDays($days))->pluck('id');
        if ($old->isNotEmpty()) {
            Scan::whereIn('id', $old)->delete();
            $this->line("Pruned {$old->count()} scan(s) older than {$days} days.");
        }
    }
}

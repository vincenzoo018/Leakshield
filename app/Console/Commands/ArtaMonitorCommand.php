<?php

namespace App\Console\Commands;

use App\Services\Cart\ArtaMonitor;
use Illuminate\Console\Command;

class ArtaMonitorCommand extends Command
{
    protected $signature = 'arta:monitor';

    protected $description = 'Check active documents against their ARTA processing period; send overdue notices (SMS + email) and CART alerts';

    public function handle(ArtaMonitor $monitor): int
    {
        $stats = $monitor->run();

        $this->info("Overdue notices sent: {$stats['escalated']}, alerts raised: {$stats['alerts']}, notices closed: {$stats['closed']}.");

        return self::SUCCESS;
    }
}

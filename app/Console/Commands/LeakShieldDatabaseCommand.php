<?php

namespace App\Console\Commands;

use App\Services\LeakShield\LeakShieldDatabase;
use Illuminate\Console\Command;

class LeakShieldDatabaseCommand extends Command
{
    protected $signature = 'leakshield:database';

    protected $description = 'Show where LeakShield keeps its metadata and how many rows each table holds';

    public function handle(LeakShieldDatabase $database): int
    {
        $status = $database->status();
        $this->line('LeakShield metadata: <info>' . $status['description'] . '</info> (leakshield_* tables)');
        $this->table(['Table', 'Rows'], collect($status['tables'])->map(fn ($n, $t) => [$t, $n])->values()->all());

        return self::SUCCESS;
    }
}

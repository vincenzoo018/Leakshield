<?php

namespace App\Services\LeakShield;

use App\Support\LeakShield\LeakShieldDb;
use App\Support\LeakShield\LeakShieldSchema;

/** Where LeakShield keeps its metadata (TrackNGo's MySQL database, leakshield_* tables) and how much it holds. */
class LeakShieldDatabase
{
    /** @return array{connection: string, driver: string, description: string, tables: array<string, int>} */
    public function status(): array
    {
        $connection = LeakShieldDb::connection();

        return [
            'connection'  => $connection,
            'driver'      => LeakShieldDb::driver(),
            'description' => LeakShieldDb::describe(),
            'tables'      => LeakShieldSchema::counts($connection),
        ];
    }
}

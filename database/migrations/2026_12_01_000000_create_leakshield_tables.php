<?php

use App\Services\LeakShield\LeakShieldDefaults;
use App\Support\LeakShield\LeakShieldDb;
use App\Support\LeakShield\LeakShieldSchema;
use Illuminate\Database\Migrations\Migration;

/**
 * LeakShield (Data Leak Prevention Monitor). The leakshield_* tables go into TrackNGo's own database (MySQL), or a
 * separate SQLite file when LEAKSHIELD_DB_CONNECTION=leakshield (App\Support\LeakShield\LeakShieldDb).
 * Only file and rule metadata is stored, never a detected value.
 */
return new class extends Migration
{
    public function up(): void
    {
        LeakShieldDb::prepareSqlite();
        LeakShieldSchema::create(LeakShieldDb::connection());

        // Roles, default detection rules, policies and settings (safe to run again)
        LeakShieldDefaults::install();
    }

    public function down(): void
    {
        LeakShieldSchema::drop(LeakShieldDb::connection());
    }
};

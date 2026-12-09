<?php

use App\Services\LeakShield\LeakShieldDefaults;
use App\Support\LeakShield\LeakShieldDb;
use App\Support\LeakShield\LeakShieldSchema;
use Illuminate\Database\Migrations\Migration;

/**
 * LeakShield (Data Leak Prevention Monitor): the leakshield_* tables in TrackNGo's own database (MySQL).
 * Only file and rule metadata is stored, never a detected value.
 */
return new class extends Migration
{
    public function up(): void
    {
        LeakShieldSchema::create(LeakShieldDb::connection());

        // Roles, default detection rules, policies and settings (safe to run again)
        LeakShieldDefaults::install();
    }

    public function down(): void
    {
        LeakShieldSchema::drop(LeakShieldDb::connection());
    }
};

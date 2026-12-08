<?php

use App\Services\LeakShield\LeakShieldDefaults;
use App\Support\LeakShield\LeakShieldDb;
use App\Support\LeakShield\LeakShieldSchema;
use Illuminate\Database\Migrations\Migration;

/**
 * LeakShield update for databases created before it: custom pattern rules (columns on leakshield_detectors), the bank
 * account and landline phone recognizers, and those data types added to the untouched system-default policies.
 */
return new class extends Migration
{
    public function up(): void
    {
        LeakShieldSchema::upgrade(LeakShieldDb::connection());
        LeakShieldDefaults::install();
        LeakShieldDefaults::extendSystemPolicies();
    }

    public function down(): void
    {
        // Additive only: the columns and rows stay (the next forward migration expects them)
    }
};

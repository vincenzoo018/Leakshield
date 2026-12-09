<?php

use App\Models\LeakShield\Detector;
use App\Models\LeakShield\Policy;
use App\Models\LeakShield\Setting;
use App\Services\LeakShield\LeakShieldDefaults;
use App\Support\LeakShield\LeakShieldDb;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Keeps LeakShield to what the project paper describes, for databases that had the extras: the detection rules
 * become the paper's list (names, locations, dates, birth dates, emails, mobile numbers, TIN, SSS, PhilHealth,
 * student IDs, card numbers), custom rules and their columns go, policies lose the removed data types (a policy left
 * with none is removed), and the backup / saved-report settings go. Alerts already raised stay as history.
 */
return new class extends Migration
{
    public function up(): void
    {
        $connection = LeakShieldDb::connection();
        $schema = Schema::connection($connection);
        if (!$schema->hasTable('leakshield_detectors')) {
            return;
        }

        $keep = array_keys(LeakShieldDefaults::DETECTORS);
        Detector::whereNotIn('entity_type', $keep)->delete();

        foreach (['is_custom', 'pattern', 'base_score', 'mask_style', 'created_by'] as $column) {
            if ($schema->hasColumn('leakshield_detectors', $column)) {
                $schema->table('leakshield_detectors', fn (Blueprint $table) => $table->dropColumn($column));
            }
        }

        // "account" is the paper's own example of a context word ("account no.")
        $card = Detector::where('entity_type', 'CREDIT_CARD')->whereNull('updated_by')->first();
        if ($card && !in_array('account', (array) $card->context_words, true)) {
            $card->update(['context_words' => [...(array) $card->context_words, 'account']]);
        }

        $defaults = collect(LeakShieldDefaults::POLICIES)->keyBy(0);
        foreach (Policy::all() as $policy) {
            $types = array_values(array_intersect((array) $policy->entity_types, $keep));
            if ($types === []) {
                $policy->delete();

                continue;
            }
            $changes = $types !== array_values((array) $policy->entity_types) ? ['entity_types' => $types] : [];
            // Untouched system defaults also get the matching description
            if ($policy->approved_by === null && $defaults->has($policy->name)) {
                $changes['description'] = $defaults[$policy->name][1];
            }
            if ($changes) {
                $policy->update($changes);
            }
        }

        Setting::whereIn('key', ['backups_enabled', 'backups_keep', 'scheduled_reports_enabled'])->delete();

        // The custom-rules migration was removed from the project; forget that it ran
        DB::table('migrations')->where('migration', '2026_12_08_000000_extend_leakshield_rules')->delete();
    }

    public function down(): void
    {
        // Removing the extras is not undone
    }
};

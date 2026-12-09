<?php

namespace App\Http\Controllers\LeakShield;

use App\Contracts\LeakShield\DetectionEngine;
use App\Models\LeakShield\Scan;
use App\Models\LeakShield\Setting;
use App\Services\Email\EmailService;
use App\Services\LeakShield\AuditLogger;
use App\Services\LeakShield\FolderGuard;
use App\Services\LeakShield\LeakShieldDatabase;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Inertia\Inertia;
use Inertia\Response;

/** LeakShield system settings, the detection engine's health and where the metadata is kept (Administrator). */
class SettingsController extends LeakShieldController
{
    private const HEALTH_CACHE = 'leakshield:engine-health';

    public function __construct(protected AuditLogger $audit) {}

    public function index(EmailService $email, FolderGuard $guard, LeakShieldDatabase $database): Response
    {
        $values = Setting::allValues();
        $lastScan = Scan::where('status', 'completed')->latest('id')->first();

        return Inertia::render('leakshield/settings/Index', [
            'settings' => [
                'email_alerts_enabled'    => (bool) (int) $values['email_alerts_enabled'],
                'scheduled_scans_enabled' => (bool) (int) $values['scheduled_scans_enabled'],
                'retention_days'          => (int) $values['retention_days'],
            ],
            'engine' => [
                'python'      => (string) config('leakshield.engine.python'),
                'script'      => (string) config('leakshield.engine.script'),
                'spacy_model' => (string) config('leakshield.engine.spacy_model'),
                'timeout'     => (int) config('leakshield.engine.timeout'),
                'last_engine' => $lastScan?->engine,
                'last_scan'   => $lastScan?->finished_at?->toIso8601String(),
                'health'      => Cache::get(self::HEALTH_CACHE),
            ],
            'limits' => [
                'max_file_mb'           => (int) config('leakshield.max_file_mb'),
                'max_files_per_scan'    => (int) config('leakshield.max_files_per_scan'),
                'max_chars_per_file'    => (int) config('leakshield.max_chars_per_file'),
                'max_findings_per_file' => (int) config('leakshield.max_findings_per_file'),
            ],
            'database'    => $database->status(),
            'roots'       => $guard->roots(),
            'email'       => ['enabled' => $email->enabled(), 'configured' => $email->mailerConfigured()],
            'permissions' => config('leakshield.permissions'),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'email_alerts_enabled'    => 'required|boolean',
            'scheduled_scans_enabled' => 'required|boolean',
            'retention_days'          => 'required|integer|min:7|max:3650',
        ]);

        $before = Setting::allValues();
        $changes = [];
        foreach ($data as $key => $value) {
            $stored = is_bool($value) ? ($value ? '1' : '0') : (string) $value;
            if ((string) ($before[$key] ?? '') !== $stored) {
                Setting::put($key, $value, $request->user()->id);
                $changes[] = str_replace('_', ' ', $key) . ' → ' . (is_bool($value) ? ($value ? 'on' : 'off') : $stored);
            }
        }
        if ($changes) {
            $this->audit->log('settings_updated', 'LeakShield settings: ' . implode('; ', $changes));
        }

        return back()->with('success', 'LeakShield settings saved.');
    }

    /** Starts the engine once and reports versions (takes a few seconds while spaCy loads) */
    public function health(DetectionEngine $engine): JsonResponse
    {
        $health = $engine->health() + ['checked_at' => now()->toIso8601String()];
        Cache::put(self::HEALTH_CACHE, $health, now()->addDay());

        return response()->json($health);
    }
}

<?php

namespace App\Services\LeakShield;

use App\Models\LeakShield\AuditLog;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Writes LeakShield's metadata-only audit log (System Flow step 7). Callers pass file name, path, SHA-256, rule and
 * count; a description must never quote a detected value. An audit failure is logged, never thrown into the action.
 */
class AuditLogger
{
    /**
     * @param  array{scan_id?: ?int, alert_id?: ?int, file_name?: ?string, file_path?: ?string, sha256?: ?string, rule?: ?string, finding_count?: ?int}  $meta
     */
    public function log(string $event, string $description, array $meta = [], ?User $actor = null): ?AuditLog
    {
        $actor ??= auth()->user();

        try {
            return AuditLog::create([
                'event'         => $event,
                'user_id'       => $actor?->id,
                'user_name'     => $actor ? mb_substr($actor->name, 0, 150) : 'LeakShield scheduler',
                'user_role'     => $actor?->role?->role_name ?? ($actor ? null : 'System'),
                'scan_id'       => $meta['scan_id'] ?? null,
                'alert_id'      => $meta['alert_id'] ?? null,
                'file_name'     => isset($meta['file_name']) ? mb_substr((string) $meta['file_name'], 0, 255) : null,
                'file_path'     => isset($meta['file_path']) ? mb_substr((string) $meta['file_path'], 0, 1000) : null,
                'sha256'        => $meta['sha256'] ?? null,
                'rule'          => isset($meta['rule']) ? mb_substr((string) $meta['rule'], 0, 100) : null,
                'finding_count' => $meta['finding_count'] ?? null,
                'description'   => mb_substr($description, 0, 500),
                'ip_address'    => app()->runningInConsole() ? null : request()->ip(),
                'created_at'    => now(),
            ]);
        } catch (Throwable $e) {
            Log::error('LeakShield audit entry could not be written', ['event' => $event, 'error' => $e->getMessage()]);

            return null;
        }
    }
}

<?php

namespace App\Models\LeakShield;

use App\Models\User;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * Metadata-only audit entry: file name, path, SHA-256, rule, count of findings and time; never a detected value.
 * Entries are append-only: changing or deleting one throws.
 */
class AuditLog extends LeakShieldModel
{
    protected $table = 'leakshield_audit_logs';

    public const UPDATED_AT = null;

    public const EVENTS = [
        'scan_started'       => 'Scan started',
        'scan_completed'     => 'Scan completed',
        'scan_failed'        => 'Scan failed',
        'file_scanned'       => 'File scanned',
        'file_failed'        => 'File not readable',
        'alert_raised'       => 'Alert raised',
        'alert_reviewed'     => 'Alert reviewed',
        'alert_emailed'      => 'Alert emailed',
        'policy_created'     => 'Policy created',
        'policy_updated'     => 'Policy updated',
        'policy_approved'    => 'Policy approved',
        'policy_toggled'     => 'Policy enabled / disabled',
        'detector_updated'   => 'Detection rule updated',
        'detector_created'   => 'Custom detection rule created',
        'detector_deleted'   => 'Custom detection rule deleted',
        'user_role_changed'  => 'User role changed',
        'user_status_changed' => 'User activated / deactivated',
        'user_created'       => 'User account created',
        'password_changed'   => 'Password changed',
        'backup_created'     => 'Database backup created',
        'reports_archived'   => 'Scheduled report export',
        'folder_added'       => 'Folder approved',
        'folder_updated'     => 'Folder updated',
        'folder_removed'     => 'Folder removed',
        'recipient_added'    => 'Alert recipient added',
        'recipient_updated'  => 'Alert recipient updated',
        'recipient_removed'  => 'Alert recipient removed',
        'settings_updated'   => 'Settings updated',
        'report_exported'    => 'Report exported',
        'samples_generated'  => 'Synthetic test files generated',
    ];

    protected $fillable = [
        'event', 'user_id', 'user_name', 'user_role', 'scan_id', 'alert_id', 'file_name', 'file_path', 'sha256', 'rule',
        'finding_count', 'description', 'ip_address', 'created_at',
    ];

    protected $casts = ['created_at' => 'datetime'];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('LeakShield audit entries cannot be changed.'));
        static::deleting(fn () => throw new LogicException('LeakShield audit entries cannot be deleted.'));
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}

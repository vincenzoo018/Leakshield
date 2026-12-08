<?php

namespace App\Models\LeakShield;

use App\Models\User;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A policy-match alert: Open, then Valid / False positive after investigation, then Resolved by the DPO. */
class Alert extends LeakShieldModel
{
    protected $table = 'leakshield_alerts';

    public const STATUSES = [
        'open'           => 'Open',
        'valid'          => 'Valid',
        'false_positive' => 'False positive',
        'resolved'       => 'Resolved',
    ];

    /** Statuses that keep a file's alert closed for good while its content is unchanged */
    public const SUPPRESSING = ['open', 'valid', 'false_positive'];

    protected $fillable = [
        'dedupe_key', 'policy_id', 'policy_name', 'scan_id', 'scan_file_id', 'last_scan_id', 'folder_id', 'folder_kind',
        'severity', 'status', 'file_name', 'file_path', 'extension', 'sha256', 'match_count', 'entity_counts', 'reason',
        'first_seen_at', 'last_seen_at', 'reviewed_by', 'reviewed_at', 'review_note', 'resolved_at', 'emailed_at',
    ];

    protected $casts = [
        'entity_counts' => 'array',
        'match_count'   => 'integer',
        'first_seen_at' => 'datetime',
        'last_seen_at'  => 'datetime',
        'reviewed_at'   => 'datetime',
        'resolved_at'   => 'datetime',
        'emailed_at'    => 'datetime',
    ];

    public function policy(): BelongsTo
    {
        return $this->belongsTo(Policy::class, 'policy_id');
    }

    public function scan(): BelongsTo
    {
        return $this->belongsTo(Scan::class, 'scan_id');
    }

    public function scanFile(): BelongsTo
    {
        return $this->belongsTo(ScanFile::class, 'scan_file_id');
    }

    public function folder(): BelongsTo
    {
        return $this->belongsTo(Folder::class, 'folder_id');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public static function dedupeKey(int $policyId, string $path, ?string $sha256): string
    {
        return hash('sha256', $policyId . '|' . strtolower(str_replace('\\', '/', $path)) . '|' . ($sha256 ?? ''));
    }
}

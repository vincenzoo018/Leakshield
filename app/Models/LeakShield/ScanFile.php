<?php

namespace App\Models\LeakShield;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One file examined by a scan: metadata, its SHA-256 and counts per entity type (never its contents). */
class ScanFile extends LeakShieldModel
{
    protected $table = 'leakshield_scan_files';

    protected $fillable = [
        'scan_id', 'folder_id', 'file_name', 'relative_path', 'path', 'extension', 'size_bytes', 'sha256', 'status',
        'error', 'records', 'findings_total', 'entity_counts', 'max_scores', 'truncated', 'note', 'is_flagged',
    ];

    protected $casts = [
        'entity_counts' => 'array',
        'max_scores'    => 'array',
        'truncated'     => 'boolean',
        'is_flagged'    => 'boolean',
        'size_bytes'    => 'integer',
    ];

    public function scan(): BelongsTo
    {
        return $this->belongsTo(Scan::class, 'scan_id');
    }

    public function folder(): BelongsTo
    {
        return $this->belongsTo(Folder::class, 'folder_id');
    }

    public function findings(): HasMany
    {
        return $this->hasMany(Finding::class, 'scan_file_id');
    }

    public function alerts(): HasMany
    {
        return $this->hasMany(Alert::class, 'scan_file_id');
    }
}

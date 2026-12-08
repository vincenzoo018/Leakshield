<?php

namespace App\Models\LeakShield;

use App\Models\User;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Scan extends LeakShieldModel
{
    protected $table = 'leakshield_scans';

    public const TRIGGERS = ['on_demand' => 'On demand', 'scheduled' => 'Scheduled'];

    protected $fillable = [
        'trigger', 'status', 'started_by', 'folders', 'engine', 'files_scanned', 'files_flagged', 'files_failed',
        'files_skipped', 'findings_total', 'alerts_raised', 'error', 'started_at', 'finished_at',
    ];

    protected $casts = [
        'folders'     => 'array',
        'engine'      => 'array',
        'started_at'  => 'datetime',
        'finished_at' => 'datetime',
    ];

    public function starter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'started_by');
    }

    public function files(): HasMany
    {
        return $this->hasMany(ScanFile::class, 'scan_id');
    }

    public function alerts(): HasMany
    {
        return $this->hasMany(Alert::class, 'scan_id');
    }

    public function durationSeconds(): ?float
    {
        return $this->finished_at ? round($this->started_at->diffInMilliseconds($this->finished_at) / 1000, 1) : null;
    }
}

<?php

namespace App\Models\LeakShield;

use App\Models\User;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** An administrator-approved folder: the only places LeakShield scans. */
class Folder extends LeakShieldModel
{
    protected $table = 'leakshield_folders';

    public const KINDS = [
        'internal' => 'Internal',
        'shared'   => 'Shared',
        'outgoing' => 'Outgoing',
    ];

    public const SCHEDULES = [
        'manual' => 'On demand only',
        'hourly' => 'Every hour',
        'daily'  => 'Daily',
        'weekly' => 'Weekly',
    ];

    protected $fillable = [
        'name', 'path', 'kind', 'allowed_extensions', 'recursive', 'schedule', 'is_active', 'description',
        'last_scanned_at', 'created_by',
    ];

    protected $casts = [
        'allowed_extensions' => 'array',
        'recursive'          => 'boolean',
        'is_active'          => 'boolean',
        'last_scanned_at'    => 'datetime',
    ];

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function scanFiles(): HasMany
    {
        return $this->hasMany(ScanFile::class, 'folder_id');
    }

    /** Shared and outgoing folders are where a sensitive file can leave the office (exfiltration indicator). */
    public function isExposed(): bool
    {
        return in_array($this->kind, ['shared', 'outgoing'], true);
    }

    /** When the scheduler will next scan this folder (it checks every 15 minutes); null for on-demand folders */
    public function nextScanAt(): ?\Illuminate\Support\Carbon
    {
        if (!$this->is_active || $this->schedule === 'manual') {
            return null;
        }
        if (!$this->last_scanned_at) {
            return now();
        }
        $next = match ($this->schedule) {
            'hourly' => $this->last_scanned_at->copy()->addHour(),
            'daily'  => $this->last_scanned_at->copy()->addDay(),
            'weekly' => $this->last_scanned_at->copy()->addWeek(),
            default  => null,
        };

        return $next ? \Illuminate\Support\Carbon::instance($next) : null;
    }

    /** Whether a scheduled scan of this folder is due now. */
    public function isDue(?\DateTimeInterface $now = null): bool
    {
        if (!$this->is_active || $this->schedule === 'manual') {
            return false;
        }
        if (!$this->last_scanned_at) {
            return true;
        }
        $now = $now ? \Illuminate\Support\Carbon::instance($now) : now();

        return match ($this->schedule) {
            'hourly' => $this->last_scanned_at->lte($now->copy()->subHour()),
            'daily'  => $this->last_scanned_at->lte($now->copy()->subDay()),
            'weekly' => $this->last_scanned_at->lte($now->copy()->subWeek()),
            default  => false,
        };
    }
}

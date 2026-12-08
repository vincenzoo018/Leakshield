<?php

namespace App\Models\LeakShield;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A data protection policy: when a scanned file meets it, an alert of its severity is raised.
 *
 *   entity_count  total findings of the listed types >= threshold
 *   record_count  records (rows, lines, paragraphs) holding any listed type >= threshold ("10 or more personal records")
 *   renamed_copy  the file has the SHA-256 of a sensitive file first seen elsewhere, with >= threshold findings
 */
class Policy extends LeakShieldModel
{
    protected $table = 'leakshield_policies';

    public const MATCH_TYPES = [
        'entity_count' => 'Number of findings',
        'record_count' => 'Number of personal records',
        'renamed_copy' => 'Renamed copy of a sensitive file',
    ];

    public const SEVERITIES = ['low' => 'Low', 'medium' => 'Medium', 'high' => 'High'];

    /** Order for comparing severities (a recipient's minimum, the bell) */
    public const SEVERITY_RANK = ['low' => 1, 'medium' => 2, 'high' => 3];

    protected $fillable = [
        'name', 'description', 'match_type', 'entity_types', 'threshold', 'severity', 'folder_kinds', 'is_enabled',
        'approval_status', 'approved_by', 'approved_at', 'created_by', 'updated_by',
    ];

    protected $casts = [
        'entity_types' => 'array',
        'folder_kinds' => 'array',
        'threshold'    => 'integer',
        'is_enabled'   => 'boolean',
        'approved_at'  => 'datetime',
    ];

    public function scopeEnforced(Builder $query): Builder
    {
        return $query->where('is_enabled', true)->where('approval_status', 'approved');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function alerts(): HasMany
    {
        return $this->hasMany(Alert::class, 'policy_id');
    }

    public function isEnforced(): bool
    {
        return $this->is_enabled && $this->approval_status === 'approved';
    }

    public function appliesToFolderKind(?string $kind): bool
    {
        return empty($this->folder_kinds) || in_array($kind, $this->folder_kinds, true);
    }

    /** e.g. "10 or more personal records" */
    public function conditionText(): string
    {
        $n = $this->threshold;

        return match ($this->match_type) {
            'record_count' => "{$n} or more personal records in one file",
            'renamed_copy' => 'Same SHA-256 as a sensitive file first seen at another path' . ($n > 1 ? " ({$n}+ findings)" : ''),
            default        => "{$n} or more findings of the listed types",
        } . (empty($this->folder_kinds) ? '' : ' in ' . implode(' or ', array_map(fn ($k) => strtolower(Folder::KINDS[$k] ?? $k), $this->folder_kinds)) . ' folders');
    }
}

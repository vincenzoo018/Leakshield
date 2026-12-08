<?php

namespace App\Models\LeakShield;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A masked finding (e.g. PH_MOBILE "09XX-XXX-4521" at "Row 12"). The raw value is never stored. */
class Finding extends LeakShieldModel
{
    protected $table = 'leakshield_findings';

    public $timestamps = false;

    protected $fillable = ['scan_file_id', 'entity_type', 'masked_value', 'score', 'location', 'method', 'context_boosted'];

    protected $casts = [
        'score'           => 'float',
        'context_boosted' => 'boolean',
    ];

    public function scanFile(): BelongsTo
    {
        return $this->belongsTo(ScanFile::class, 'scan_file_id');
    }
}

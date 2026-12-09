<?php

namespace App\Models\LeakShield;

use App\Models\User;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A Detection Rule: one entity type the engine detects, with its minimum confidence and context words. */
class Detector extends LeakShieldModel
{
    protected $table = 'leakshield_detectors';

    public const CATEGORIES = [
        'personal'   => 'Personal data',
        'contact'    => 'Contact details',
        'identifier' => 'Government / student ID',
        'financial'  => 'Financial data',
    ];

    public const METHODS = [
        'ner'      => 'Named entity recognition (spaCy)',
        'pattern'  => 'Pattern (regular expression)',
        'checksum' => 'Pattern + Luhn checksum',
    ];

    protected $fillable = [
        'entity_type', 'label', 'category', 'method', 'description', 'min_score', 'context_words',
        'supports_context', 'is_enabled', 'updated_by',
    ];

    protected $casts = [
        'min_score'        => 'float',
        'context_words'    => 'array',
        'supports_context' => 'boolean',
        'is_enabled'       => 'boolean',
    ];

    public function editor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    /** entity type => label, for every detector (used to label counts everywhere) */
    public static function labels(): array
    {
        return static::query()->pluck('label', 'entity_type')->all();
    }
}

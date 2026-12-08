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
        'secret'     => 'Credentials and secrets',
        'technical'  => 'Technical',
    ];

    public const METHODS = [
        'ner'      => 'Named entity recognition (spaCy)',
        'pattern'  => 'Pattern (regular expression)',
        'checksum' => 'Pattern + Luhn checksum',
    ];

    /** How a custom rule's findings are masked */
    public const MASK_STYLES = [
        'last4' => 'Keep last 4 digits (XXX-1234)',
        'full'  => 'Hide all (XXX-XXXX)',
    ];

    protected $fillable = [
        'entity_type', 'label', 'category', 'method', 'description', 'min_score', 'context_words',
        'supports_context', 'is_enabled', 'is_custom', 'pattern', 'base_score', 'mask_style', 'created_by', 'updated_by',
    ];

    protected $casts = [
        'min_score'        => 'float',
        'base_score'       => 'float',
        'context_words'    => 'array',
        'supports_context' => 'boolean',
        'is_enabled'       => 'boolean',
        'is_custom'        => 'boolean',
    ];

    /** Custom pattern rules the engine builds for this scan: [{entity, regex, score, context, mask}] */
    public static function customForEngine(): array
    {
        return static::query()->where('is_custom', true)->where('is_enabled', true)->whereNotNull('pattern')->get()
            ->map(fn (Detector $d) => [
                'entity'  => $d->entity_type,
                'regex'   => $d->pattern,
                'score'   => (float) ($d->base_score ?? 0.6),
                'context' => array_values((array) ($d->context_words ?? [])),
                'mask'    => $d->mask_style ?: 'full',
            ])->values()->all();
    }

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

<?php

namespace App\Models\LeakShield;

use App\Models\User;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Who receives LeakShield alert emails, and from which severity up. */
class AlertRecipient extends LeakShieldModel
{
    protected $table = 'leakshield_alert_recipients';

    protected $fillable = ['name', 'email', 'min_severity', 'is_active', 'created_by'];

    protected $casts = ['is_active' => 'boolean'];

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function wants(string $severity): bool
    {
        return (Policy::SEVERITY_RANK[$severity] ?? 0) >= (Policy::SEVERITY_RANK[$this->min_severity] ?? 3);
    }
}

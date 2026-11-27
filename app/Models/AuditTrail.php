<?php

namespace App\Models;

use App\Services\Document\DocumentConfidentiality;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class AuditTrail extends Model
{
    use HasFactory;

    protected $table = 'audit_trail';

    protected $primaryKey = 'audit_id';

    protected $fillable = [
        'document_id',
        'category',
        'user_id',
        'user_role',
        'department',
        'document_ref',
        'action',
        'description',
        'ip_address',
        'timestamp',
    ];

    protected $casts = [
        'timestamp' => 'datetime',
    ];

    public function toArray()
    {
        $data = parent::toArray();
        $data['description'] = $this->visibleDescription();
        // Network addresses are for the Admin only (investigating suspicious activity)
        if (!self::showsIpTo(auth()->user())) {
            unset($data['ip_address']);
        }

        return $data;
    }

    public static function showsIpTo(?User $viewer): bool
    {
        return (bool) $viewer?->hasRole('Admin');
    }

    /**
     * Entries written before Nov 2026 quoted the first characters of a file or signature hash ("SHA-256 cf06…").
     * The hashes stay in the database for integrity checks; the trail only says what happened.
     */
    public static function withoutHashes(?string $text): ?string
    {
        return $text === null ? null : trim((string) preg_replace('/\s*SHA-256\s+[0-9a-f]{6,64}…?/iu', '', $text));
    }

    /** The trail stays visible for monitoring; descriptions quoting a confidential document do not. */
    public function visibleDescription(?User $viewer = null): ?string
    {
        if ($this->description === null || !$this->document_id) {
            return self::withoutHashes($this->description);
        }

        $guard = app(DocumentConfidentiality::class);

        return self::withoutHashes($guard->canViewContentsById((int) $this->document_id, $viewer ?? auth()->user())
            ? $this->description
            : $guard->redactAuditDescription((string) $this->action, (string) $this->description));
    }

    public function document()
    {
        return $this->belongsTo(Document::class, 'document_id', 'document_id');
    }

    public function user()
    {
        return $this->belongsTo(User::class, 'user_id', 'id');
    }

    public function scopeSystemTrail($query)
    {
        return $query->where('category', 'system');
    }

    public function scopeActionTrail($query)
    {
        return $query->where('category', 'action');
    }
}

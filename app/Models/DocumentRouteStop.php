<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One person on a document's route, in order; approved once approved_at is set (see App\Services\Document\DocumentRoute).
 * previously_approved_at: they had approved it before it was returned to its uploader, so they check it again.
 */
class DocumentRouteStop extends Model
{
    protected $primaryKey = 'route_stop_id';

    protected $fillable = [
        'document_id',
        'user_id',
        'position',
        'signs',
        'approved_at',
        'previously_approved_at',
    ];

    protected $casts = [
        'signs'                  => 'boolean',
        'approved_at'            => 'datetime',
        'previously_approved_at' => 'datetime',
        'position'               => 'integer',
    ];

    /** They approved it before the last return and have not approved the correction yet */
    public function isRecheck(): bool
    {
        return $this->approved_at === null && $this->previously_approved_at !== null;
    }

    public function document()
    {
        return $this->belongsTo(Document::class, 'document_id', 'document_id');
    }

    public function user()
    {
        return $this->belongsTo(User::class, 'user_id', 'id');
    }
}

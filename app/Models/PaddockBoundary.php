<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One version of a paddock's drawn outline. Rows are never edited: a version is only closed
 * (current_paddock_id NULL, superseded_at set) when it is redrawn or removed.
 */
class PaddockBoundary extends Model
{
    use BelongsToCompany;

    public const UPDATED_AT = null;

    protected $fillable = [
        'company_id',
        'paddock_id',
        'current_paddock_id',
        'geometry',
        'area_ha',
        'centroid_lng',
        'centroid_lat',
        'min_lng',
        'min_lat',
        'max_lng',
        'max_lat',
        'source',
        'created_by_user_id',
        'created_at',
        'superseded_at',
    ];

    protected $casts = [
        'company_id' => 'integer',
        'paddock_id' => 'integer',
        'current_paddock_id' => 'integer',
        'created_by_user_id' => 'integer',
        'geometry' => 'array',
        'created_at' => 'immutable_datetime',
        'superseded_at' => 'immutable_datetime',
    ];

    public function paddock(): BelongsTo
    {
        return $this->belongsTo(Paddock::class);
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }
}

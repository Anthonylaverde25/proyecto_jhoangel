<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A physical place of a company where batches stay (pasture paddock or pen).
 */
class Paddock extends Model
{
    use BelongsToCompany;

    protected $fillable = [
        'company_id',
        'name',
        'code',
        'area_ha',
        'rest_target_days',
        'kind',
        'is_active',
        'notes',
    ];

    protected $casts = [
        'company_id' => 'integer',
        'rest_target_days' => 'integer',
        'is_active' => 'boolean',
    ];

    public function stays(): HasMany
    {
        return $this->hasMany(BatchPaddockStay::class);
    }

    public function openStays(): HasMany
    {
        return $this->hasMany(BatchPaddockStay::class)->whereNull('left_on');
    }
}

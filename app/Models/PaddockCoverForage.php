<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A forage of a paddock's cover, with the day it was sown when known. */
class PaddockCoverForage extends Model
{
    use BelongsToCompany;

    protected $fillable = [
        'company_id',
        'paddock_forage_cover_id',
        'forage_id',
        'sown_on',
    ];

    protected $casts = [
        'company_id' => 'integer',
        'paddock_forage_cover_id' => 'integer',
        'forage_id' => 'integer',
        'sown_on' => 'date:Y-m-d',
    ];

    public function forage(): BelongsTo
    {
        return $this->belongsTo(Forage::class);
    }
}

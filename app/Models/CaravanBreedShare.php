<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One breed of an animal's real composition, as a share over 65536. A NULL breed is the part
 * inherited from a crossbred animal of unknown make-up ("sin detalle").
 */
class CaravanBreedShare extends Model
{
    protected $fillable = ['caravan_id', 'breed_id', 'share'];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'caravan_id' => 'integer',
        'breed_id' => 'integer',
        'share' => 'integer',
    ];

    public function caravan(): BelongsTo
    {
        return $this->belongsTo(Caravan::class);
    }

    public function breed(): BelongsTo
    {
        return $this->belongsTo(Breed::class);
    }
}

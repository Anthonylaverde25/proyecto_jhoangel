<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** An animal of a step to Cría. */
class BreedingStepAnimal extends Model
{
    use BelongsToCompany;

    protected $fillable = [
        'company_id',
        'breeding_step_id',
        'caravan_id',
        'was_pregnant',
        'caravan_movement_id',
        'became_replacement',
        'from_category_id',
        'from_subcategory_id',
    ];

    protected $casts = [
        'company_id' => 'integer',
        'breeding_step_id' => 'integer',
        'caravan_id' => 'integer',
        'was_pregnant' => 'boolean',
        'caravan_movement_id' => 'integer',
        'became_replacement' => 'boolean',
        'from_category_id' => 'integer',
        'from_subcategory_id' => 'integer',
    ];

    public function step(): BelongsTo
    {
        return $this->belongsTo(BreedingStep::class, 'breeding_step_id');
    }

    public function caravan(): BelongsTo
    {
        return $this->belongsTo(Caravan::class);
    }
}

<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

/** A kind of land present in a paddock (App\Core\Enums\PaddockEnvironment) and its hectares, if known. */
class PaddockEnvironmentRecord extends Model
{
    use BelongsToCompany;

    protected $table = 'paddock_environments';

    protected $fillable = [
        'company_id',
        'paddock_id',
        'environment',
        'area_ha',
        'recorded_by_user_id',
    ];

    protected $casts = [
        'company_id' => 'integer',
        'paddock_id' => 'integer',
        'recorded_by_user_id' => 'integer',
    ];
}

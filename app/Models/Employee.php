<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A person on a company's staff (infrastructure mapping only). */
class Employee extends Model
{
    protected $table = 'employees';

    /** @var string[] */
    protected $fillable = ['company_id', 'first_name', 'last_name', 'phone'];

    public function fullName(): string
    {
        return trim($this->first_name . ' ' . $this->last_name);
    }
}

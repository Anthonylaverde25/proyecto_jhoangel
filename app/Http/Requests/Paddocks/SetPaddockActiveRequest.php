<?php

declare(strict_types=1);

namespace App\Http\Requests\Paddocks;

use Illuminate\Foundation\Http\FormRequest;

class SetPaddockActiveRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['is_active' => ['required', 'boolean']];
    }
}

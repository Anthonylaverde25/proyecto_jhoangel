<?php

declare(strict_types=1);

namespace App\Http\Requests\Genetics;

use Illuminate\Foundation\Http\FormRequest;

class GetDescendantsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'generations' => ['nullable', 'integer', 'min:1', 'max:6'],
        ];
    }
}

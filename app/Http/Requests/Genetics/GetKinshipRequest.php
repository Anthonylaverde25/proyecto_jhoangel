<?php

declare(strict_types=1);

namespace App\Http\Requests\Genetics;

use Illuminate\Foundation\Http\FormRequest;

class GetKinshipRequest extends FormRequest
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
            'a' => ['required', 'integer', 'min:1'],
            'b' => ['required', 'integer', 'min:1'],
        ];
    }
}

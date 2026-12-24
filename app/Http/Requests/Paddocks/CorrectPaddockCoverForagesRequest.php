<?php

declare(strict_types=1);

namespace App\Http\Requests\Paddocks;

use Illuminate\Foundation\Http\FormRequest;

/** Every plant the current use is left with, not only the ones that change. */
class CorrectPaddockCoverForagesRequest extends FormRequest
{
    use ReadsCoverForages;

    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['forages' => ['present', 'array', 'max:30'], ...$this->forageRules()];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['forages.present' => 'Indicá qué plantas tiene.', ...$this->forageMessages()];
    }
}

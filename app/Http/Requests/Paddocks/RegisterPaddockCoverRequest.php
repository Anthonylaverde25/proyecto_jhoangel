<?php

declare(strict_types=1);

namespace App\Http\Requests\Paddocks;

use App\Core\Enums\PaddockLandUse;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** What the paddock is for, since when, and its forages. The rules between dates are the domain's. */
class RegisterPaddockCoverRequest extends FormRequest
{
    use ReadsCoverForages;

    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'land_use' => ['required', Rule::enum(PaddockLandUse::class)],
            // null = the producer does not know since when; only for the oldest one.
            'started_on' => ['present', 'nullable', 'date_format:Y-m-d'],
            // Only for a past use; the current one has no end.
            'ended_on' => ['nullable', 'date_format:Y-m-d'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'forages' => ['sometimes', 'array', 'max:30'],
            ...$this->forageRules(),
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'land_use.required' => 'Indicá para qué está el potrero.',
            'land_use.enum' => 'El uso del potrero no es válido.',
            'started_on.present' => 'Indicá desde cuándo.',
            'started_on.date_format' => 'La fecha tiene el formato AAAA-MM-DD.',
            'ended_on.date_format' => 'La fecha tiene el formato AAAA-MM-DD.',
            'notes.max' => 'Las notas tienen hasta 2000 caracteres.',
            ...$this->forageMessages(),
        ];
    }

    public function landUse(): PaddockLandUse
    {
        return PaddockLandUse::from((string) $this->validated('land_use'));
    }
}

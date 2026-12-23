<?php

declare(strict_types=1);

namespace App\Http\Requests\Paddocks;

use App\Core\Enums\PaddockLandUse;
use App\Core\ValueObjects\CoverForage;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** What the paddock is for, since when, and its forages. The rules between dates are the domain's. */
class RegisterPaddockCoverRequest extends FormRequest
{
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
            'forages.*.forage_id' => ['required', 'integer'],
            'forages.*.sown_on' => ['nullable', 'date_format:Y-m-d'],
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
            'forages.*.sown_on.date_format' => 'La fecha tiene el formato AAAA-MM-DD.',
        ];
    }

    public function landUse(): PaddockLandUse
    {
        return PaddockLandUse::from((string) $this->validated('land_use'));
    }

    /** @return list<CoverForage> */
    public function forages(): array
    {
        return array_values(array_map(
            static fn (array $row): CoverForage => new CoverForage((int) $row['forage_id'], $row['sown_on'] ?? null),
            $this->validated('forages') ?? [],
        ));
    }
}

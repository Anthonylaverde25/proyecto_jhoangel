<?php

declare(strict_types=1);

namespace App\Http\Requests\BirthOrders;

use App\Application\DTOs\BirthOrders\RegisterBirthsByAiDTO;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Calvings dictated to an AI client, by the mother's tag as the user said it. `dry_run` checks
 * without writing. Breed, coat and sire go as said: the sheet's rules resolve them or ask back.
 */
class RegisterBirthsByAiRequest extends FormRequest
{
    public const MAX_BIRTHS = 50;

    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, string> */
    public function rules(): array
    {
        return [
            'dry_run' => 'nullable|boolean',
            'round_date' => 'nullable|date_format:Y-m-d|before_or_equal:today',
            'births' => 'required|array|min:1|max:' . self::MAX_BIRTHS,
            'births.*.caravan' => 'required|string|max:40',
            'births.*.outcome' => 'required|string|in:LIVE,STILLBORN,PERINATAL_DEATH',
            'births.*.calf_sex' => 'nullable|string|in:M,H',
            'births.*.calf_weight' => 'nullable|numeric|gt:0|max:200',
            'births.*.calf_breed' => 'nullable|string|max:60',
            'births.*.calf_color' => 'nullable|string|max:60',
            'births.*.calf_tag' => 'nullable|string|max:100',
            'births.*.father' => 'nullable|string|max:40',
            'births.*.birth_date' => 'nullable|date_format:Y-m-d|before_or_equal:today',
            'births.*.observations' => 'nullable|string|max:500',
            'not_weighed_rest' => 'nullable|boolean',
            'weighing_incident' => 'sometimes|nullable|array',
            'weighing_incident.type' => 'required_with:weighing_incident|in:SCALE_BROKEN,NO_SCALE,ANIMAL_NOT_WEIGHABLE,OTHER',
            'weighing_incident.detail' => 'nullable|string|max:500',
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'births.max' => 'Se registran hasta ' . self::MAX_BIRTHS . ' partos por vez.',
            'births.*.outcome.in' => 'El resultado tiene que ser Parió, Nació muerto o Murió al pie. El aborto se registra aparte.',
            'births.*.calf_weight.gt' => 'El peso al nacer tiene que ser mayor a cero.',
            'births.*.calf_weight.max' => 'El peso al nacer no puede superar los 200 kg.',
            'births.*.birth_date.before_or_equal' => 'La fecha del parto no puede ser futura.',
            'round_date.before_or_equal' => 'La fecha de la recorrida no puede ser futura.',
        ];
    }

    public function toDto(int $companyId, ?int $userId): RegisterBirthsByAiDTO
    {
        $text = static fn (mixed $value): ?string => is_string($value) && trim($value) !== '' ? trim($value) : null;

        return new RegisterBirthsByAiDTO(
            companyId: $companyId,
            userId: $userId,
            roundDate: (string) ($this->validated('round_date') ?? date('Y-m-d')),
            dryRun: filter_var($this->validated('dry_run') ?? false, FILTER_VALIDATE_BOOLEAN),
            births: array_map(static fn (array $row): array => [
                'tag' => trim((string) $row['caravan']),
                'outcome' => (string) $row['outcome'],
                'calf_sex' => $text($row['calf_sex'] ?? null),
                'calf_weight' => isset($row['calf_weight']) && $row['calf_weight'] !== '' ? (float) $row['calf_weight'] : null,
                'calf_breed' => $text($row['calf_breed'] ?? null),
                'calf_color' => $text($row['calf_color'] ?? null),
                'calf_tag' => $text($row['calf_tag'] ?? null),
                'father' => $text($row['father'] ?? null),
                'birth_date' => $text($row['birth_date'] ?? null),
                'observations' => $text($row['observations'] ?? null),
            ], array_values((array) $this->validated('births'))),
            notWeighedRest: filter_var($this->validated('not_weighed_rest') ?? false, FILTER_VALIDATE_BOOLEAN),
            weighingIncident: \App\Application\DTOs\Dest01\Dest01SubmissionDTO::weighingIncidentFrom($this->validated('weighing_incident'))
        );
    }
}

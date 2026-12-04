<?php

declare(strict_types=1);

namespace App\Http\Requests\WeaningOrders;

use App\Application\DTOs\WeaningOrders\ExecuteWeaningOrderByAiDTO;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Calves of an open weaning order dictated to an AI client: the order by its code as said, `all`
 * for every pending calf (minus `except`) or only the calves listed, and what was said of each.
 */
final class ExecuteWeaningOrderByAiRequest extends FormRequest
{
    public const MAX_CALVES = 120;

    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, string> */
    public function rules(): array
    {
        return [
            'dry_run' => 'nullable|boolean',
            'order' => 'required|string|max:40',
            'weaning_date' => 'required|date_format:Y-m-d|before_or_equal:today',
            'weaning_type' => 'nullable|string|in:TRADITIONAL,ANTICIPATED,EARLY',
            'all' => 'nullable|boolean',
            'keep_rest' => 'nullable|boolean',
            'except' => 'nullable|array|max:' . self::MAX_CALVES,
            'except.*' => 'string|max:40',
            'calves' => 'nullable|array|max:' . self::MAX_CALVES,
            'calves.*.caravan' => 'required|string|max:40',
            'calves.*.category' => 'nullable|string|max:80',
            'calves.*.weight' => 'nullable|numeric|gt:0|max:2000',
            'calves.*.notes' => 'nullable|string|max:500',
            // The user said the calves told without a weight were not weighed.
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
            'weaning_date.required' => 'Falta la fecha del destete: preguntala.',
            'weaning_date.before_or_equal' => 'La fecha del destete no puede ser futura.',
            'calves.*.weight.gt' => 'El peso tiene que ser mayor a cero.',
        ];
    }

    public function toDto(int $companyId, ?int $userId): ExecuteWeaningOrderByAiDTO
    {
        return new ExecuteWeaningOrderByAiDTO(
            companyId: $companyId,
            userId: $userId,
            dryRun: filter_var($this->validated('dry_run') ?? false, FILTER_VALIDATE_BOOLEAN),
            order: trim((string) $this->validated('order')),
            weaningDate: (string) $this->validated('weaning_date'),
            weaningType: $this->validated('weaning_type'),
            all: filter_var($this->validated('all') ?? false, FILTER_VALIDATE_BOOLEAN),
            except: array_values(array_map(static fn ($t): string => trim((string) $t), (array) ($this->validated('except') ?? []))),
            calves: array_map(static fn (array $c): array => [
                'tag' => trim((string) $c['caravan']),
                'category' => isset($c['category']) && trim((string) $c['category']) !== '' ? trim((string) $c['category']) : null,
                'weight' => isset($c['weight']) && $c['weight'] !== '' ? (float) $c['weight'] : null,
                'notes' => isset($c['notes']) && trim((string) $c['notes']) !== '' ? trim((string) $c['notes']) : null,
            ], array_values((array) ($this->validated('calves') ?? []))),
            keepRest: filter_var($this->validated('keep_rest') ?? false, FILTER_VALIDATE_BOOLEAN),
            notWeighedRest: filter_var($this->validated('not_weighed_rest') ?? false, FILTER_VALIDATE_BOOLEAN),
            weighingIncident: \App\Application\DTOs\Dest01\Dest01SubmissionDTO::weighingIncidentFrom($this->validated('weighing_incident')),
        );
    }
}

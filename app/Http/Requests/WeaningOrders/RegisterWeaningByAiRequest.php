<?php

declare(strict_types=1);

namespace App\Http\Requests\WeaningOrders;

use App\Application\DTOs\WeaningOrders\RegisterWeaningByAiDTO;
use Illuminate\Foundation\Http\FormRequest;

/**
 * A weaning dictated to an AI client. The day is required (it is the day it happened, never in the
 * future); each destination is a batch the client resolved, a new weaning batch with its management
 * system, or "quedan en su lote"; each calf comes by its tag as said.
 */
final class RegisterWeaningByAiRequest extends FormRequest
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
            'weaning_date' => 'required|date_format:Y-m-d|before_or_equal:today',
            'weaning_type' => 'nullable|string|in:TRADITIONAL,ANTICIPATED,EARLY',
            'destinations' => 'required|array|min:1|max:10',
            'destinations.*.key' => 'required|string|max:40|distinct',
            'destinations.*.target_batch_id' => 'nullable|integer',
            'destinations.*.new_batch_name' => 'nullable|string|max:255',
            'destinations.*.is_confined' => 'nullable|boolean',
            'destinations.*.stays_in_place' => 'nullable|boolean',
            'calves' => 'required|array|min:1|max:' . self::MAX_CALVES,
            'calves.*.caravan' => 'required|string|max:40',
            'calves.*.destination_key' => 'nullable|string|max:40',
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
            'calves.max' => 'Se registran hasta ' . self::MAX_CALVES . ' crías por vez.',
            'calves.*.weight.gt' => 'El peso tiene que ser mayor a cero.',
        ];
    }

    public function toDto(int $companyId, ?int $userId): RegisterWeaningByAiDTO
    {
        return new RegisterWeaningByAiDTO(
            companyId: $companyId,
            userId: $userId,
            dryRun: filter_var($this->validated('dry_run') ?? false, FILTER_VALIDATE_BOOLEAN),
            weaningDate: (string) $this->validated('weaning_date'),
            weaningType: $this->validated('weaning_type'),
            destinations: array_map(static fn (array $d): array => [
                'key' => (string) $d['key'],
                'target_batch_id' => isset($d['target_batch_id']) ? (int) $d['target_batch_id'] : null,
                'new_batch_name' => isset($d['new_batch_name']) && trim((string) $d['new_batch_name']) !== '' ? trim((string) $d['new_batch_name']) : null,
                'is_confined' => array_key_exists('is_confined', $d) && $d['is_confined'] !== null ? filter_var($d['is_confined'], FILTER_VALIDATE_BOOLEAN) : null,
                'stays_in_place' => filter_var($d['stays_in_place'] ?? false, FILTER_VALIDATE_BOOLEAN),
            ], array_values((array) $this->validated('destinations'))),
            calves: array_map(static fn (array $c): array => [
                'tag' => trim((string) $c['caravan']),
                'destination_key' => isset($c['destination_key']) && $c['destination_key'] !== '' ? (string) $c['destination_key'] : null,
                'category' => isset($c['category']) && trim((string) $c['category']) !== '' ? trim((string) $c['category']) : null,
                'weight' => isset($c['weight']) && $c['weight'] !== '' ? (float) $c['weight'] : null,
                'notes' => isset($c['notes']) && trim((string) $c['notes']) !== '' ? trim((string) $c['notes']) : null,
            ], array_values((array) $this->validated('calves'))),
            notWeighedRest: filter_var($this->validated('not_weighed_rest') ?? false, FILTER_VALIDATE_BOOLEAN),
            weighingIncident: \App\Application\DTOs\Dest01\Dest01SubmissionDTO::weighingIncidentFrom($this->validated('weighing_incident'))
        );
    }
}

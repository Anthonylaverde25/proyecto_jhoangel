<?php

declare(strict_types=1);

namespace App\Http\Requests\ServiceOrders;

use App\Application\DTOs\ServiceOrders\RecordAiDiagnosesDTO;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Verdicts dictated to an AI client, by caravan tag as the user said it. The order is optional
 * (the tag tells it). `dry_run` checks without writing. An empty may leave the service batch to
 * the batch the user named, as at the chute; with the bulls still in, that is the only way.
 * `rest_pregnant` states every vientre still sin tactar of the order pregnant ("el resto preñadas"),
 * so the dictation names only the exceptions and is not capped by how many are pending.
 */
class RecordAiDiagnosesRequest extends FormRequest
{
    public const MAX_DIAGNOSES = 50;

    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, string> */
    public function rules(): array
    {
        return [
            'service_order_id' => 'nullable|integer|min:1',
            'diagnosis_date' => 'nullable|date_format:Y-m-d|before_or_equal:today',
            'dry_run' => 'nullable|boolean',
            'rest_pregnant' => 'nullable|boolean',
            'diagnoses' => 'required_unless:rest_pregnant,true,1|array|max:' . self::MAX_DIAGNOSES,
            'diagnoses.*.caravan' => 'required|string|max:40',
            'diagnoses.*.is_pregnant' => 'required|boolean',
            'diagnoses.*.gestation_stage' => 'nullable|string|in:head,body,tail',
            // Any figure as the user said it: one outside the range comes back as a doubt of that row.
            'diagnoses.*.gestation_months' => 'nullable|numeric|min:0|max:99',
            'diagnoses.*.empty_destination_batch_id' => 'nullable|integer|min:1',
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'diagnosis_date.before_or_equal' => 'La fecha del tacto no puede ser futura.',
            'diagnoses.required_unless' => 'Dictá al menos un vientre, o decí que el resto está preñado.',
            'diagnoses.max' => 'Se registran hasta ' . self::MAX_DIAGNOSES . ' vientres por vez.',
        ];
    }

    public function toDto(int $companyId, ?int $userId): RecordAiDiagnosesDTO
    {
        $orderId = $this->validated('service_order_id');

        return new RecordAiDiagnosesDTO(
            serviceOrderId: $orderId !== null ? (int) $orderId : null,
            companyId: $companyId,
            userId: $userId,
            diagnosisDate: (string) ($this->validated('diagnosis_date') ?? date('Y-m-d')),
            dryRun: filter_var($this->validated('dry_run') ?? false, FILTER_VALIDATE_BOOLEAN),
            restPregnant: filter_var($this->validated('rest_pregnant') ?? false, FILTER_VALIDATE_BOOLEAN),
            diagnoses: array_map(static fn (array $row): array => [
                'tag' => trim((string) $row['caravan']),
                'is_pregnant' => filter_var($row['is_pregnant'], FILTER_VALIDATE_BOOLEAN),
                'gestation_stage' => isset($row['gestation_stage']) && $row['gestation_stage'] !== '' ? (string) $row['gestation_stage'] : null,
                'gestation_months' => isset($row['gestation_months']) && $row['gestation_months'] !== '' ? (float) $row['gestation_months'] : null,
                'empty_destination_batch_id' => isset($row['empty_destination_batch_id']) ? (int) $row['empty_destination_batch_id'] : null,
            ], array_values((array) ($this->validated('diagnoses') ?? [])))
        );
    }
}

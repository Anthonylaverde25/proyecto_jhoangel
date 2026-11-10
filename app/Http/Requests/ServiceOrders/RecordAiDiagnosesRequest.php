<?php

declare(strict_types=1);

namespace App\Http\Requests\ServiceOrders;

use App\Application\DTOs\ServiceOrders\RecordAiDiagnosesDTO;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Verdicts dictated to an AI client. No destination batch: moving an empty is decided on the screen.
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
            'diagnosis_date' => 'nullable|date_format:Y-m-d|before_or_equal:today',
            'diagnoses' => 'required|array|min:1|max:' . self::MAX_DIAGNOSES,
            'diagnoses.*.caravan_id' => 'required|integer',
            'diagnoses.*.is_pregnant' => 'required|boolean',
            'diagnoses.*.gestation_stage' => 'nullable|string|in:head,body,tail',
            'diagnoses.*.gestation_months' => 'nullable|numeric|min:0|max:9.5',
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'diagnosis_date.before_or_equal' => 'La fecha del tacto no puede ser futura.',
            'diagnoses.max' => 'Se registran hasta ' . self::MAX_DIAGNOSES . ' vientres por vez.',
        ];
    }

    public function toDto(int $serviceOrderId, int $companyId, ?int $userId): RecordAiDiagnosesDTO
    {
        return new RecordAiDiagnosesDTO(
            serviceOrderId: $serviceOrderId,
            companyId: $companyId,
            userId: $userId,
            diagnosisDate: (string) ($this->validated('diagnosis_date') ?? date('Y-m-d')),
            diagnoses: array_map(static fn (array $row): array => [
                'caravan_id' => (int) $row['caravan_id'],
                'is_pregnant' => filter_var($row['is_pregnant'], FILTER_VALIDATE_BOOLEAN),
                'gestation_stage' => isset($row['gestation_stage']) && $row['gestation_stage'] !== '' ? (string) $row['gestation_stage'] : null,
                'gestation_months' => isset($row['gestation_months']) && $row['gestation_months'] !== '' ? (float) $row['gestation_months'] : null,
            ], array_values((array) $this->validated('diagnoses')))
        );
    }
}

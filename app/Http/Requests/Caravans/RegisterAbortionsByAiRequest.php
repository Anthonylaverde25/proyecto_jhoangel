<?php

declare(strict_types=1);

namespace App\Http\Requests\Caravans;

use App\Application\DTOs\Caravans\RegisterAbortionsByAiDTO;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Abortions dictated to an AI client, by the female's tag as said. `dry_run` checks without
 * writing; `becomes_cow` travels only when the user said it.
 */
class RegisterAbortionsByAiRequest extends FormRequest
{
    public const MAX_ABORTIONS = 20;

    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, string> */
    public function rules(): array
    {
        return [
            'dry_run' => 'nullable|boolean',
            'aborted_on' => 'nullable|date_format:Y-m-d|before_or_equal:today',
            'abortions' => 'required|array|min:1|max:' . self::MAX_ABORTIONS,
            'abortions.*.caravan' => 'required|string|max:40',
            'abortions.*.aborted_on' => 'nullable|date_format:Y-m-d|before_or_equal:today',
            'abortions.*.becomes_cow' => 'nullable|boolean',
            'abortions.*.notes' => 'nullable|string|max:500',
            'abortions.*.gestation_months' => 'nullable|numeric|min:1|max:10',
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'abortions.max' => 'Se registran hasta ' . self::MAX_ABORTIONS . ' abortos por vez.',
            'aborted_on.before_or_equal' => 'La fecha del aborto no puede ser futura.',
            'abortions.*.aborted_on.before_or_equal' => 'La fecha del aborto no puede ser futura.',
        ];
    }

    public function toDto(int $companyId, ?int $userId): RegisterAbortionsByAiDTO
    {
        return new RegisterAbortionsByAiDTO(
            companyId: $companyId,
            userId: $userId,
            abortedOn: (string) ($this->validated('aborted_on') ?? date('Y-m-d')),
            dryRun: filter_var($this->validated('dry_run') ?? false, FILTER_VALIDATE_BOOLEAN),
            abortions: array_map(static fn (array $row): array => [
                'tag' => trim((string) $row['caravan']),
                'aborted_on' => isset($row['aborted_on']) && $row['aborted_on'] !== '' ? (string) $row['aborted_on'] : null,
                'becomes_cow' => array_key_exists('becomes_cow', $row) && $row['becomes_cow'] !== null
                    ? filter_var($row['becomes_cow'], FILTER_VALIDATE_BOOLEAN)
                    : null,
                'notes' => isset($row['notes']) && trim((string) $row['notes']) !== '' ? trim((string) $row['notes']) : null,
                'gestation_months' => isset($row['gestation_months']) && $row['gestation_months'] !== '' ? (float) $row['gestation_months'] : null,
            ], array_values((array) $this->validated('abortions')))
        );
    }
}

<?php

declare(strict_types=1);

namespace App\Http\Requests\ServiceOrders;

use App\Application\DTOs\ServiceOrders\AiClosingDictationDTO;
use App\Core\Enums\NotDiagnosedReason;
use App\Core\Enums\ServiceClosureBullAction;
use App\Core\Enums\ServiceClosureRemainingFemalesAction;
use App\Core\Enums\ConceptionOrigin;
use App\Http\Requests\Concerns\ValidatesBreedingStep;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * The decisions of "Cerrar orden" stated to an AI client. Bulls go to a single batch, as on the
 * screen; the closing day is today unless the user said another.
 */
class CloseServiceOrderByAiRequest extends FormRequest
{
    use ValidatesBreedingStep;

    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'closing_date' => 'nullable|date_format:Y-m-d|before_or_equal:today',
            'observations' => 'nullable|string|max:1000',
            'not_diagnosed' => 'nullable|array|max:200',
            'dry_run' => 'nullable|boolean',
            'not_diagnosed.*.caravan' => 'required|string|max:40',
            'not_diagnosed.*.reason' => ['required', Rule::enum(NotDiagnosedReason::class)->only(NotDiagnosedReason::declarable())],
            'not_diagnosed.*.notes' => 'nullable|string|max:255',
            // Pending vientres stated empty at the closing (with the bulls still in, only here).
            'empties' => 'nullable|array|max:200',
            'empties.*' => 'string|max:40',
            'rest_not_diagnosed_reason' => ['nullable', Rule::enum(NotDiagnosedReason::class)->only(NotDiagnosedReason::declarable())],
            'pregnant' => 'nullable|array|max:200',
            'pregnant.*' => 'string|max:40',
            // When the pregnant ones that were with other bulls before got pregnant, in the user's words.
            'conception_origins' => 'nullable|array|max:400',
            'conception_origins.*.female_caravan_id' => 'required|integer|distinct',
            'conception_origins.*.origin' => ['required', Rule::enum(ConceptionOrigin::class)],
            // How the pregnant ones of each Recría batch become Cría.
            'breeding_steps' => 'nullable|array|max:20',
            'breeding_steps.*.batch_id' => 'required|integer|distinct',
            ...$this->dictatedBreedingStepRules('breeding_steps.*.'),
            'empties_target_batch_id' => 'nullable|integer',
            'bull_action' => ['nullable', Rule::enum(ServiceClosureBullAction::class)],
            'bull_destination_batch_id' => 'nullable|integer',
            'scheduled_movement_date' => 'nullable|date_format:Y-m-d|required_if:bull_action,' . ServiceClosureBullAction::SCHEDULE->value,
            'remaining_females_action' => ['nullable', Rule::enum(ServiceClosureRemainingFemalesAction::class)],
            'remaining_females_target_batch_id' => 'nullable|integer|required_if:remaining_females_action,' . ServiceClosureRemainingFemalesAction::MOVE_OUT->value,
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'closing_date.before_or_equal' => 'La fecha de cierre no puede ser futura.',
            'scheduled_movement_date.required_if' => 'Indicá la fecha programada del traslado de los toros.',
            'remaining_females_target_batch_id.required_if' => 'Indicá el lote al que salen los vientres no preñados.',
        ];
    }

    public function closingDate(): string
    {
        return (string) ($this->validated('closing_date') ?? date('Y-m-d'));
    }

    public function toDto(int $serviceOrderId, int $companyId, ?int $userId): AiClosingDictationDTO
    {
        $observations = $this->validated('observations');
        $int = fn (string $key): ?int => $this->validated($key) !== null ? (int) $this->validated($key) : null;
        $bullAction = $this->validated('bull_action');
        $remaining = $this->validated('remaining_females_action');

        return new AiClosingDictationDTO(
            serviceOrderId: $serviceOrderId,
            companyId: $companyId,
            userId: $userId,
            closingDate: $this->closingDate(),
            dryRun: filter_var($this->validated('dry_run') ?? false, FILTER_VALIDATE_BOOLEAN),
            observations: is_string($observations) && trim($observations) !== '' ? trim($observations) : null,
            emptyTags: array_values(array_map(static fn ($tag): string => trim((string) $tag), (array) ($this->validated('empties') ?? []))),
            notDiagnosed: array_values(array_map(static fn (array $row): array => [
                'tag' => trim((string) $row['caravan']),
                'reason' => (string) $row['reason'],
                'notes' => isset($row['notes']) && trim((string) $row['notes']) !== '' ? trim((string) $row['notes']) : null,
            ], (array) ($this->validated('not_diagnosed') ?? []))),
            emptiesTargetBatchId: $int('empties_target_batch_id'),
            bullAction: $bullAction !== null ? ServiceClosureBullAction::from((string) $bullAction) : null,
            bullDestinationBatchId: $int('bull_destination_batch_id'),
            scheduledMovementDate: $this->validated('scheduled_movement_date'),
            remainingFemalesAction: $remaining !== null ? ServiceClosureRemainingFemalesAction::from((string) $remaining) : null,
            remainingFemalesTargetBatchId: $int('remaining_females_target_batch_id'),
            restNotDiagnosedReason: $this->validated('rest_not_diagnosed_reason'),
            pregnantTags: array_values(array_map(static fn ($tag): string => trim((string) $tag), (array) ($this->validated('pregnant') ?? []))),
            conceptionOrigins: array_map(
                static fn (string $origin): ConceptionOrigin => ConceptionOrigin::from($origin),
                array_column((array) ($this->validated('conception_origins') ?? []), 'origin', 'female_caravan_id')
            ),
            breedingSteps: array_values(array_map(
                fn (array $row): array => $this->dictatedBreedingStep($row, (int) $row['batch_id']),
                (array) ($this->validated('breeding_steps') ?? [])
            ))
        );
    }
}

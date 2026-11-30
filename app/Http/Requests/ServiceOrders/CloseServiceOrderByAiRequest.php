<?php

declare(strict_types=1);

namespace App\Http\Requests\ServiceOrders;

use App\Application\DTOs\ServiceOrders\CloseServiceOrderByAiDTO;
use App\Application\DTOs\ServiceOrders\MarkFemalesNotDiagnosedDTO;
use App\Core\Enums\NotDiagnosedReason;
use App\Core\Enums\ServiceClosureBullAction;
use App\Core\Enums\ServiceClosureRemainingFemalesAction;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * The decisions of "Cerrar orden" stated to an AI client. Bulls go to a single batch, as on the
 * screen; the closing day is today unless the user said another.
 */
class CloseServiceOrderByAiRequest extends FormRequest
{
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
            'not_diagnosed.*.female_caravan_id' => 'required|integer',
            'not_diagnosed.*.reason' => ['required', Rule::enum(NotDiagnosedReason::class)],
            'not_diagnosed.*.notes' => 'nullable|string|max:255',
            // Pending vientres stated empty at the closing (with the bulls still in, only here).
            'empties' => 'nullable|array|max:200',
            'empties.*' => 'integer|distinct',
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

    public function toDto(int $serviceOrderId, int $companyId, ?int $userId): CloseServiceOrderByAiDTO
    {
        $observations = $this->validated('observations');
        $int = fn (string $key): ?int => $this->validated($key) !== null ? (int) $this->validated($key) : null;
        $bullAction = $this->validated('bull_action');
        $remaining = $this->validated('remaining_females_action');

        return new CloseServiceOrderByAiDTO(
            serviceOrderId: $serviceOrderId,
            companyId: $companyId,
            userId: $userId,
            closingDate: $this->closingDate(),
            observations: is_string($observations) && trim($observations) !== '' ? trim($observations) : null,
            notDiagnosed: MarkFemalesNotDiagnosedDTO::rowsFromArray((array) ($this->validated('not_diagnosed') ?? [])),
            emptyFemaleIds: array_values(array_map('intval', (array) ($this->validated('empties') ?? []))),
            emptiesTargetBatchId: $int('empties_target_batch_id'),
            bullAction: $bullAction !== null ? ServiceClosureBullAction::from((string) $bullAction) : null,
            bullDestinationBatchId: $int('bull_destination_batch_id'),
            scheduledMovementDate: $this->validated('scheduled_movement_date'),
            remainingFemalesAction: $remaining !== null ? ServiceClosureRemainingFemalesAction::from((string) $remaining) : null,
            remainingFemalesTargetBatchId: $int('remaining_females_target_batch_id')
        );
    }
}

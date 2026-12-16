<?php

declare(strict_types=1);

namespace App\Http\Requests\ServiceOrders;

use App\Application\DTOs\ServiceOrders\WithdrawBullsByAiDTO;
use App\Core\Enums\FemalesAfterService;
use Illuminate\Foundation\Http\FormRequest;

/**
 * "Sacamos los toros" from an AI client: the order (or one of its bulls, as the user said it), the
 * day, and the batches named for all or for single bulls. `dry_run` checks without writing.
 */
class WithdrawBullsByAiRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, string> */
    public function rules(): array
    {
        return [
            'service_order_id' => 'nullable|integer|min:1',
            'bull' => 'nullable|string|max:40',
            'withdrawal_date' => 'nullable|date_format:Y-m-d|before_or_equal:today',
            'dry_run' => 'nullable|boolean',
            'destination_batch_id' => 'nullable|integer|min:1',
            'bull_destinations' => 'nullable|array|max:20',
            'bull_destinations.*.bull' => 'required|string|max:40',
            'bull_destinations.*.destination_batch_id' => 'required|integer|min:1',
            'observations' => 'nullable|string|max:1000',
            'females_after_service' => 'nullable|in:MOVE_OUT,STAY_WITH_BULLS',
            'females_paddock_id' => 'nullable|integer|min:1',
            // The paddock its females go to has bulls too: how they stay with them.
            ...PlaceDecisionRules::rules(),
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['withdrawal_date.before_or_equal' => 'La fecha del retiro no puede ser futura.'];
    }

    public function toDto(int $companyId, ?int $userId): WithdrawBullsByAiDTO
    {
        $int = fn (string $key): ?int => $this->validated($key) !== null ? (int) $this->validated($key) : null;

        return new WithdrawBullsByAiDTO(
            companyId: $companyId,
            userId: $userId,
            serviceOrderId: $int('service_order_id'),
            bullTag: $this->validated('bull'),
            withdrawalDate: (string) ($this->validated('withdrawal_date') ?? date('Y-m-d')),
            dryRun: filter_var($this->validated('dry_run') ?? false, FILTER_VALIDATE_BOOLEAN),
            defaultDestinationBatchId: $int('destination_batch_id'),
            bullDestinations: array_map(static fn (array $row): array => [
                'bull' => trim((string) $row['bull']),
                'batch_id' => (int) $row['destination_batch_id'],
            ], array_values((array) ($this->validated('bull_destinations') ?? []))),
            observations: $this->validated('observations'),
            femalesAfterService: $this->validated('females_after_service') !== null ? FemalesAfterService::from((string) $this->validated('females_after_service')) : null,
            femalesPaddockId: $int('females_paddock_id'),
            placeDecisions: PlaceDecisionRules::read($this->validated('place_decisions') ?? [])
        );
    }
}

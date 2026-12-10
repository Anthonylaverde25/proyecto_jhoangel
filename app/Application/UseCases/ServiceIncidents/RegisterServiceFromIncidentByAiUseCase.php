<?php

declare(strict_types=1);

namespace App\Application\UseCases\ServiceIncidents;

use App\Core\Entities\ServiceOrderEntity;
use App\Core\Enums\ServiceOrderIncidentType;
use App\Core\Exceptions\ServiceOrderDomainException;
use App\Core\Interfaces\IServiceOrderIncidentRepository;
use Illuminate\Support\Facades\DB;

/**
 * «Registrar como servicio» of an unplanned crossing (P13/P16) asked through an AI channel
 * (assistant, MCP, WhatsApp). The review runs the very same registration inside a transaction that
 * is rolled back, so it shows exactly what would be created and fails with the same messages;
 * recording runs it for real. Only crossings: a conception outside its service is settled on screen.
 */
final class RegisterServiceFromIncidentByAiUseCase
{
    public function __construct(
        private readonly IServiceOrderIncidentRepository $incidents,
        private readonly RegisterServiceFromIncidentUseCase $register,
    ) {
    }

    /**
     * @param list<int>|null $batchIds null = every batch of the crossing
     * @return array<string, mixed> what was (or would be) registered
     *
     * @throws ServiceOrderDomainException
     */
    public function __invoke(int $incidentId, int $companyId, int $userId, ?string $startDate, string $endDate, ?array $batchIds, bool $dryRun): array
    {
        $incident = $this->incidents->find($incidentId, $companyId)
            ?? throw ServiceOrderDomainException::domainError('La novedad no existe.');
        if ($incident['type'] !== ServiceOrderIncidentType::UNPLANNED_CROSSING->value) {
            throw ServiceOrderDomainException::domainError('Por este canal sólo se registra como servicio un cruce no planificado; lo demás se resuelve desde la pantalla de la orden.');
        }

        $meta = $incident['metadata'];
        $startDate ??= isset($meta['date']) ? substr((string) $meta['date'], 0, 10) : null;
        if ($startDate === null) {
            throw ServiceOrderDomainException::domainError('Indicá desde cuándo estuvieron juntos los toros y los vientres.');
        }
        if ($endDate < $startDate) {
            throw ServiceOrderDomainException::domainError('La fecha en que se separaron es anterior a la del cruce.');
        }

        $run = fn (): array => ($this->register)($incidentId, $companyId, $userId, $startDate, $endDate, $batchIds, null);
        $orders = $dryRun ? $this->rehearse($run) : $run();

        return [
            'dry_run' => $dryRun,
            'recorded' => !$dryRun,
            'incident_id' => $incidentId,
            'start_date' => $startDate,
            'end_date' => $endDate,
            'bulls' => array_values(array_map('strval', (array) ($meta['bull_tags'] ?? []))),
            'orders' => array_map(static fn (ServiceOrderEntity $order): array => [
                // A rehearsal leaves no order behind: no id nor code to show.
                'order_id' => $dryRun ? null : (int) $order->getId(),
                'code' => $dryRun ? null : $order->getCode(),
                'batch_name' => $order->getServedBatchesLabel(),
                'females' => count($order->getFemaleCaravanIds()),
            ], $orders),
        ];
    }

    /**
     * Runs the registration and undoes it: the review shows what would be created, writes nothing.
     *
     * @param callable(): list<ServiceOrderEntity> $run
     * @return list<ServiceOrderEntity>
     */
    private function rehearse(callable $run): array
    {
        DB::beginTransaction();
        try {
            return $run();
        } finally {
            DB::rollBack();
        }
    }
}

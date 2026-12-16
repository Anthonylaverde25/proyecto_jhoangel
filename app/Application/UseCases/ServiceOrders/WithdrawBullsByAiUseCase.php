<?php

declare(strict_types=1);

namespace App\Application\UseCases\ServiceOrders;

use App\Application\DTOs\ServiceOrders\CloseServiceOrderDTO;
use App\Application\DTOs\ServiceOrders\WithdrawBullsByAiDTO;
use App\Application\Services\ServiceJoining;
use App\Application\UseCases\Paddocks\ReviewPaddockMovePlaceUseCase;
use App\Core\Entities\ServiceOrderEntity;
use App\Core\Enums\FemalesAfterService;
use App\Core\Enums\ServiceOrderStatus;
use App\Core\Exceptions\ServiceOrderDomainException;
use App\Core\Interfaces\IBatchRepository;
use App\Core\Interfaces\IServiceOrderRepository;
use App\Core\Services\CaravanTagMatcher;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * "Sacamos los toros": the withdrawal of the whole torada from an AI client, checked first.
 *
 * The same use case as the screen ends the service; the order stays open for the tacto. Each bull
 * goes to the batch the user named for him, else to the batch named for all, else back to the
 * batch he came from (a recorded movement, never guessed): that origin is the suggestion shown
 * before the yes. A bull whose destination is unknown is a doubt; nothing moves until it is said.
 * Checking runs inside a transaction that is rolled back.
 */
final class WithdrawBullsByAiUseCase
{
    public const SAID = 'SAID';
    public const FOR_ALL = 'FOR_ALL';
    public const ORIGIN = 'ORIGIN';

    public function __construct(
        private readonly IServiceOrderRepository $orders,
        private readonly IBatchRepository $batches,
        private readonly CloseServiceOrderWithBullWithdrawalUseCase $withdraw,
        private readonly ServiceJoining $joining,
        private readonly ReviewPaddockMovePlaceUseCase $reviewPlace,
    ) {
    }

    /**
     * @return array<string, mixed>
     *
     * @throws ServiceOrderDomainException
     */
    public function __invoke(WithdrawBullsByAiDTO $dto): array
    {
        $order = $this->resolveOrder($dto);
        $this->assertInService($order);

        $bulls = $this->activeBulls($order);
        $origins = $this->orders->findBullOrigins((int) $order->getId(), array_keys($bulls), $dto->companyId);
        $problems = [];

        $said = [];
        foreach ($dto->bullDestinations as $row) {
            $match = CaravanTagMatcher::match($row['bull'], array_values($bulls));
            if ($match->isFound()) {
                $said[(int) $match->match['id']] = $row['batch_id'];
            } else {
                $problems[] = ['said' => $row['bull'], 'kind' => 'BULL_NOT_FOUND', 'message' => "«{$row['bull']}» no es un toro en servicio de la orden {$order->getCode()}."];
            }
        }

        $plan = [];
        foreach ($bulls as $bullId => $bull) {
            [$batchId, $source] = match (true) {
                isset($said[$bullId]) => [$said[$bullId], self::SAID],
                $dto->defaultDestinationBatchId !== null => [$dto->defaultDestinationBatchId, self::FOR_ALL],
                default => [$this->usableOrigin($origins[$bullId] ?? null), self::ORIGIN],
            };
            $row = [
                'caravan_id' => $bullId,
                'identification' => $bull['identification'],
                'origin_batch_name' => $origins[$bullId]['batch_name'] ?? null,
                'destination_batch_id' => $batchId,
                'destination_batch_name' => null,
                'source' => $batchId !== null ? $source : null,
            ];

            $problem = $batchId === null
                ? "¿A qué lote va {$bull['identification']}? No se sabe de qué lote vino."
                : $this->destinationProblem($batchId, $order, $bull['identification'], $row);
            if ($problem !== null) {
                $problems[] = ['said' => $bull['identification'], 'kind' => 'NEEDS_DESTINATION', 'message' => $problem];
            }
            $plan[] = $row;
        }

        // In a juntada its females may stay with the other order's bulls: the user decides.
        $juntada = $this->joining->endPreview((int) $order->getId(), $dto->companyId);
        $placeReview = null;
        if ($juntada['requires_choice']) {
            $paddock = $juntada['paddock']['name'] ?? 'el potrero';
            $others = implode(' y ', array_map(static fn (array $side): string => (implode(', ', array_column($side['other_bulls'], 'tag')) ?: 'los toros') . " de {$side['code']}", $juntada['sides']));
            $batchNames = implode(', ', array_column($juntada['batches'], 'name'));
            if ($dto->femalesAfterService === null) {
                $problems[] = ['said' => $batchNames, 'kind' => 'FEMALES_IN_JUNTADA', 'message' => "{$batchNames} comparten {$paddock} con {$others}: ¿salen del potrero ese día (y a cuál) o se quedan con esos toros, que las siguen sirviendo?"];
            } elseif ($dto->femalesAfterService === FemalesAfterService::MOVE_OUT && $dto->femalesPaddockId === null) {
                $problems[] = ['said' => $batchNames, 'kind' => 'FEMALES_PADDOCK_REQUIRED', 'message' => "¿A qué potrero salen {$batchNames}?"];
            } elseif ($dto->femalesAfterService === FemalesAfterService::MOVE_OUT) {
                // With bulls in that paddock the user says how they stay with them, as in any move.
                $placeReview = ($this->reviewPlace)(array_column($juntada['batches'], 'id'), $dto->femalesPaddockId, $dto->withdrawalDate, $dto->companyId, false, $dto->placeDecisions);
                foreach ($placeReview['missing'] ?? [] as $message) {
                    $problems[] = ['said' => $batchNames, 'kind' => 'PLACE_QUESTION', 'message' => $message];
                }
            }
        }

        $answer = [
            'dry_run' => $dto->dryRun,
            'recorded' => false,
            'order_id' => (int) $order->getId(),
            'code' => $order->getCode(),
            'batch_name' => $order->getServedBatchesLabel(),
            'withdrawal_date' => $dto->withdrawalDate,
            'bulls' => $plan,
            'juntada' => $juntada['requires_choice'] ? [
                'paddock' => $juntada['paddock']['name'] ?? null,
                'batches' => array_column($juntada['batches'], 'name'),
                'other_orders' => array_map(static fn (array $side): array => ['code' => $side['code'], 'bulls' => array_column($side['other_bulls'], 'tag')], $juntada['sides']),
                'females_after_service' => $dto->femalesAfterService?->value,
            ] : null,
            'place_review' => $placeReview,
            'problems' => $problems,
        ];
        if ($problems !== []) {
            return $answer;
        }

        DB::beginTransaction();
        try {
            $result = ($this->withdraw)(new CloseServiceOrderDTO(
                serviceOrderId: (int) $order->getId(),
                companyId: $dto->companyId,
                userId: (int) ($dto->userId ?? 0),
                withdrawalDate: $dto->withdrawalDate,
                bullDestinations: array_column($plan, 'destination_batch_id', 'caravan_id'),
                observations: $dto->observations,
                femalesAfterService: $dto->femalesAfterService,
                femalesPaddockId: $dto->femalesPaddockId,
                placeDecisions: $dto->placeDecisions
            ));
            $dto->dryRun ? DB::rollBack() : DB::commit();
        } catch (Throwable $e) {
            DB::rollBack();
            throw $e;
        }

        /** @var ServiceOrderEntity $after */
        $after = $result['order'];
        $summary = $after->getDiagnosisSummary()->toArray();

        return [
            'recorded' => !$dto->dryRun,
            'suggested_diagnosis_date' => $after->getSuggestedDiagnosisDate(),
            'summary' => [
                'total' => $summary['total'],
                'pregnant' => $summary['pregnant'],
                'empty' => $summary['empty'],
                'unchecked' => $summary['unchecked'],
                'empty_to_confirm' => $summary['empty_to_confirm'],
            ],
            'reopened_female_count' => count($result['reopened_female_ids']),
        ] + $answer;
    }

    /** @throws ServiceOrderDomainException */
    private function resolveOrder(WithdrawBullsByAiDTO $dto): ServiceOrderEntity
    {
        if ($dto->serviceOrderId !== null) {
            return $this->orders->findById($dto->serviceOrderId, $dto->companyId)
                ?? throw ServiceOrderDomainException::domainError('La orden de servicio no existe.');
        }

        $said = trim((string) $dto->bullTag);
        if ($said === '') {
            throw ServiceOrderDomainException::domainError('Indicá la orden, el lote o el toro que sale.');
        }

        // The bull tells the order: a bull serves in one order at a time.
        $found = [];
        foreach ($this->orders->findOpenOrderIdsHoldingFemales(null, $dto->companyId) as $orderId) {
            $order = $this->orders->findById($orderId, $dto->companyId);
            if ($order === null || $order->getStatus() !== ServiceOrderStatus::APPROVED) {
                continue;
            }
            if (CaravanTagMatcher::match($said, array_values($this->activeBulls($order)))->isFound()) {
                $found[] = $order;
            }
        }

        if (count($found) === 1) {
            return $found[0];
        }

        throw ServiceOrderDomainException::domainError($found === []
            ? "«{$said}» no es un toro en servicio en ninguna orden."
            : "«{$said}» coincide con toros de varias órdenes: " . implode(', ', array_map(static fn (ServiceOrderEntity $o): string => $o->getCode(), $found)) . '. ¿Cuál es?');
    }

    /** @throws ServiceOrderDomainException */
    private function assertInService(ServiceOrderEntity $order): void
    {
        if ($order->getStatus() === ServiceOrderStatus::APPROVED) {
            return;
        }

        throw ServiceOrderDomainException::domainError(match ($order->getStatus()) {
            ServiceOrderStatus::BULLS_WITHDRAWN, ServiceOrderStatus::SERVICE_ENDED => "Los toros de la orden {$order->getCode()} ya se retiraron"
                . ($order->getActualEndDate() !== null ? ' el ' . date('d/m/Y', (int) strtotime($order->getActualEndDate())) : '') . '.',
            default => "La orden {$order->getCode()} no está en servicio: no tiene toros para retirar.",
        });
    }

    /** @return array<int, array{id: int, identification: string}> the bulls in the batch now, by id */
    private function activeBulls(ServiceOrderEntity $order): array
    {
        $active = $order->getActiveMaleCaravanIds();
        $bulls = [];
        foreach ($order->getMaleDetails() as $male) {
            $id = (int) $male['male_caravan_id'];
            if (in_array($id, $active, true)) {
                $bulls[$id] = ['id' => $id, 'identification' => (string) ($male['identification'] ?? $id)];
            }
        }

        return $bulls;
    }

    /** @param array{batch_id: int, batch_name: string, moved_on: string}|null $origin */
    private function usableOrigin(?array $origin): ?int
    {
        if ($origin === null) {
            return null;
        }
        $batch = $this->batches->findById((int) $origin['batch_id']);

        return $batch !== null && $batch->isActive() && !$batch->isSystem() ? (int) $origin['batch_id'] : null;
    }

    /** @param array<string, mixed> $row filled with the destination's name when it is usable */
    private function destinationProblem(int $batchId, ServiceOrderEntity $order, string $bull, array &$row): ?string
    {
        if (in_array($batchId, $this->orders->servedBatchIdsOf((int) $order->getId()), true)) {
            return "{$bull} no puede quedar en un lote del servicio: decí a qué lote va.";
        }
        $batch = $this->batches->findById($batchId);
        if ($batch === null || !$batch->isActive() || $batch->isSystem()) {
            return "El lote al que va {$bull} no existe o no está activo.";
        }
        $row['destination_batch_name'] = $batch->getName();

        return null;
    }
}

<?php

declare(strict_types=1);

namespace App\Application\UseCases\ServiceOrders;

use App\Application\DTOs\RegisterGestationDiagnosisDTO;
use App\Application\DTOs\ServiceOrders\RecordAiDiagnosesDTO;
use App\Application\UseCases\Caravans\RegisterGestationDiagnosisUseCase;
use App\Core\Entities\CaravanEntity;
use App\Core\Enums\FemaleReproductiveVerdict;
use App\Core\Enums\GestationStage;
use App\Core\Exceptions\DomainException;
use App\Core\Exceptions\ServiceOrderDomainException;
use App\Core\Interfaces\ICaravanRepository;
use App\Core\Interfaces\IServiceOrderRepository;
use Illuminate\Support\Facades\DB;

/**
 * Tacto verdicts dictated to an AI client ("la 1234 preñada, la 1240 vacía").
 *
 * Each verdict goes through the same use case as the screen, so every rule of the tacto holds.
 * What an AI client cannot do: move an empty out of the batch (that is decided on the screen).
 * All or nothing, so a rejected caravan never leaves the rest half recorded; and a verdict
 * already recorded that day is not recorded again, so a retried call adds no re-check.
 */
final class RecordAiDiagnosesUseCase
{
    public const RECORDED = 'RECORDED';
    public const ALREADY_RECORDED = 'ALREADY_RECORDED';

    public function __construct(
        private readonly IServiceOrderRepository $serviceOrderRepository,
        private readonly ICaravanRepository $caravanRepository,
        private readonly RegisterGestationDiagnosisUseCase $registerDiagnosis
    ) {
    }

    /**
     * @return list<array{caravan_id: int, identification: string, verdict: string, previous_verdict: string, outcome: string, conception_warning?: string}>
     *
     * @throws ServiceOrderDomainException
     */
    public function __invoke(RecordAiDiagnosesDTO $dto): array
    {
        $order = $this->serviceOrderRepository->findById($dto->serviceOrderId, $dto->companyId)
            ?? throw ServiceOrderDomainException::domainError('La orden de servicio no existe.');

        $ids = array_map(static fn (array $row): int => $row['caravan_id'], $dto->diagnoses);
        if (count($ids) !== count(array_unique($ids))) {
            throw ServiceOrderDomainException::domainError('Una caravana aparece dos veces: dictá un solo resultado por vientre.');
        }

        try {
            return DB::transaction(function () use ($dto, $order): array {
                $results = [];
                foreach ($dto->diagnoses as $row) {
                    $results[] = $this->recordOne($dto, $order->getCode(), $row);
                }

                return $results;
            });
        } catch (ServiceOrderDomainException $e) {
            throw $e;
        } catch (DomainException $e) {
            throw ServiceOrderDomainException::domainError($e->getMessage());
        }
    }

    /**
     * @param array{caravan_id: int, is_pregnant: bool, gestation_stage: ?string, gestation_months: ?float} $row
     * @return array{caravan_id: int, identification: string, verdict: string, previous_verdict: string, outcome: string, conception_warning?: string}
     *
     * @throws DomainException
     */
    private function recordOne(RecordAiDiagnosesDTO $dto, string $orderCode, array $row): array
    {
        $caravan = $this->caravanRepository->findById($row['caravan_id']);
        if ($caravan === null || $caravan->getCompanyId() !== $dto->companyId) {
            throw ServiceOrderDomainException::domainError("La caravana {$row['caravan_id']} no existe en la empresa activa.");
        }

        $identification = $caravan->getIdentification()->getValue();
        $current = $this->serviceOrderRepository->findFemaleVerdict($dto->serviceOrderId, $row['caravan_id'])
            ?? throw ServiceOrderDomainException::domainError("{$identification} no es un vientre de la orden {$orderCode}.");

        $verdict = $row['is_pregnant'] ? FemaleReproductiveVerdict::PREGNANT : FemaleReproductiveVerdict::EMPTY;
        $result = [
            'caravan_id' => $row['caravan_id'],
            'identification' => $identification,
            'verdict' => $verdict->value,
            'previous_verdict' => $current['reproductive_status'],
            'outcome' => self::RECORDED,
        ];

        if ($this->isAlreadyRecorded($current, $verdict, $dto->diagnosisDate, $caravan, $row)) {
            return ['outcome' => self::ALREADY_RECORDED] + $result;
        }

        $recorded = ($this->registerDiagnosis)(new RegisterGestationDiagnosisDTO(
            caravanId: $row['caravan_id'],
            serviceOrderId: $dto->serviceOrderId,
            isPregnant: $row['is_pregnant'],
            gestationStage: $row['gestation_stage'],
            gestationMonths: $row['gestation_months'],
            diagnosisDate: $dto->diagnosisDate,
            emptyDestinationBatchId: null,
            userId: $dto->userId
        ), $dto->companyId);

        $warning = $recorded->conceptionWarning();

        return $warning !== null ? $result + ['conception_warning' => $warning['message']] : $result;
    }

    /**
     * The same verdict on the same day, with nothing new about the gestation, is a repeat.
     *
     * @param array{reproductive_status: string, diagnosed_at: ?string} $current
     * @param array{gestation_stage: ?string, gestation_months: ?float} $row
     */
    private function isAlreadyRecorded(array $current, FemaleReproductiveVerdict $verdict, string $date, CaravanEntity $caravan, array $row): bool
    {
        if ($current['reproductive_status'] !== $verdict->value || $current['diagnosed_at'] !== $date) {
            return false;
        }

        if ($verdict === FemaleReproductiveVerdict::EMPTY || ($row['gestation_months'] === null && $row['gestation_stage'] === null)) {
            return true;
        }

        $gestation = $caravan->getActiveGestation();
        if ($gestation === null) {
            return false;
        }

        if ($row['gestation_months'] !== null) {
            return $gestation->getGestationMonths() !== null
                && abs($gestation->getGestationMonths() - $row['gestation_months']) < 0.001;
        }

        return $gestation->getGestationStage() === GestationStage::from((string) $row['gestation_stage']);
    }
}

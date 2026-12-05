<?php

declare(strict_types=1);

namespace App\Application\Services;

use App\Application\DTOs\BirthOrders\EmitBirthOrderDTO;
use App\Core\Entities\BirthOrderEntity;
use App\Core\Enums\TransferOrderKind;
use App\Core\Exceptions\BirthOrderDomainException;
use App\Core\Interfaces\IBirthOrderRepository;

/**
 * One birth order per calving season.
 *
 * A season is the pregnancies of one service order, wherever its females were moved since (a cow
 * moved as empty and found pregnant at a later diagnosis still belongs to it); a pregnancy that came
 * from no service order belongs to the season of the batch its mother is in. The season's first
 * calving opens its order with every female still pregnant in it, so the order stays open across the
 * rounds and shows how far the season went; a female of the season missing from the roll joins it
 * as unplanned instead of opening another order.
 *
 * Shared by "Registrar partos" (screen and AI channels) and by the PAR-01 sheet printed blank.
 */
final class BirthSeasonOrders
{
    public function __construct(
        private readonly IBirthOrderRepository $repository,
        private readonly BirthOrderFactory $factory
    ) {
    }

    /**
     * The pregnant females grouped by calving season.
     *
     * @param array<int, array{identification: string, batch_id: ?int, gestation_id: ?int, service_order_id: ?int, service_order_code: ?string}> $factsByMotherId
     * @return array<string, array{service_order_id: ?int, service_order_code: ?string, batch_id: ?int, mother_ids: list<int>, tags: list<string>}>
     */
    public function group(array $factsByMotherId): array
    {
        $seasons = [];

        foreach ($factsByMotherId as $motherId => $fact) {
            $serviceOrderId = $fact['service_order_id'];
            $batchId = $serviceOrderId === null ? $fact['batch_id'] : null;
            $key = self::key($serviceOrderId, $batchId);

            $seasons[$key] ??= [
                'service_order_id' => $serviceOrderId,
                'service_order_code' => $fact['service_order_code'],
                'batch_id' => $batchId,
                'mother_ids' => [],
                'tags' => [],
            ];
            $seasons[$key]['mother_ids'][] = (int) $motherId;
            $seasons[$key]['tags'][] = $fact['identification'];
        }

        return $seasons;
    }

    public static function key(?int $serviceOrderId, ?int $batchId): string
    {
        return $serviceOrderId !== null ? "service:{$serviceOrderId}" : 'batch:' . ($batchId ?? 'none');
    }

    /**
     * The code of the open order of a season, or null when its first calving has not come yet.
     *
     * @param array{service_order_id: ?int, batch_id: ?int} $season
     */
    public function openOrderCode(array $season, int $companyId): ?string
    {
        return $this->repository->findOpenSeasonOrderCode($season['service_order_id'], $season['batch_id'], $companyId);
    }

    /**
     * The open order of the season with the season's given females in its roll: the one already
     * open (they join it as unplanned when it did not list them), or a new one with every female
     * still pregnant in the season.
     *
     * @param array{service_order_id: ?int, service_order_code: ?string, batch_id: ?int, mother_ids: list<int>, tags: list<string>} $season
     * @return array{order: BirthOrderEntity, created: bool}
     *
     * @throws BirthOrderDomainException
     */
    public function orderFor(
        array $season,
        int $companyId,
        ?int $userId,
        ?string $periodStart = null,
        ?string $responsable = null,
        ?string $observations = null,
        ?int $employeeId = null
    ): array {
        $code = $this->openOrderCode($season, $companyId);

        if ($code === null) {
            return ['order' => $this->open($season, $companyId, $userId, $periodStart, $responsable, $observations, $employeeId), 'created' => true];
        }

        $order = $this->repository->findByCode($code, $companyId) ?? throw BirthOrderDomainException::notFound();
        $missing = array_values(array_filter(
            $season['mother_ids'],
            fn (int $motherId) => $order->animalByMotherId($motherId) === null
        ));

        if ($missing === []) {
            return ['order' => $order, 'created' => false];
        }

        $facts = $this->repository->motherFacts($missing, $companyId);
        $tags = [];

        foreach ($missing as $motherId) {
            $order->addUnplanned($motherId, $facts[$motherId]['gestation_id'] ?? null, $facts[$motherId]['batch_id'] ?? null);
            $tags[] = $facts[$motherId]['identification'] ?? (string) $motherId;
        }

        $saved = $this->repository->save(
            $order,
            $userId,
            'Sumada(s) a la parición de su servicio: ' . implode(', ', $tags)
        );

        return ['order' => $saved, 'created' => false];
    }

    /**
     * @param array{service_order_id: ?int, service_order_code: ?string, batch_id: ?int, mother_ids: list<int>, tags: list<string>} $season
     *
     * @throws BirthOrderDomainException
     */
    private function open(
        array $season,
        int $companyId,
        ?int $userId,
        ?string $periodStart,
        ?string $responsable,
        ?string $observations,
        ?int $employeeId = null
    ): BirthOrderEntity {
        $roll = array_values(array_unique([
            ...$season['mother_ids'],
            ...$this->repository->freeSeasonMothers($season['service_order_id'], $season['batch_id'], $companyId),
        ]));

        return $this->factory->create(
            new EmitBirthOrderDTO(
                companyId: $companyId,
                requestedByUserId: $userId,
                periodStart: $periodStart,
                periodEnd: null,
                responsable: $responsable,
                observations: $observations,
                motherIds: $roll,
                issue: true,
                employeeId: $employeeId
            ),
            TransferOrderKind::REGISTERED,
            $season['service_order_code'] !== null
                ? "Parición del servicio {$season['service_order_code']}: abierta con sus primeros partos"
                : 'Parición de preñadas sin orden de servicio: abierta con sus primeros partos'
        );
    }
}

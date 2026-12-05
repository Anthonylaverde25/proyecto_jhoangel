<?php

declare(strict_types=1);

namespace App\Application\UseCases\BirthOrders;

use App\Application\DTOs\BirthOrders\BirthFieldData;
use App\Application\DTOs\BirthOrders\EmitBirthOrderDTO;
use App\Application\DTOs\Par01\Par01SubmissionDTO;
use App\Application\Services\BirthOrderRosterBuilder;
use App\Application\Services\BirthOrderSubmissionBuilder;
use App\Application\Services\BirthSeasonOrders;
use App\Application\UseCases\WorkTemplates\ProcessPar01SubmissionUseCase;
use App\Core\Entities\BirthOrderEntity;
use App\Core\Exceptions\BirthOrderDomainException;
use App\Core\Exceptions\DomainException;
use App\Core\Exceptions\Par01ValidationException;
use App\Core\Interfaces\IBirthOrderRepository;
use Illuminate\Support\Facades\DB;

/**
 * "Registrar partos": the calvings already happened and the system learns them afterwards, without
 * the user having to know which order each female is in.
 *
 * A calving season has one birth order: the one of its service order. A female held by an open
 * order has her calving registered there. A free one joins the open order of her season (as an
 * unplanned line: a pregnancy found at a later diagnosis, say); when her season has none yet, the
 * first calving opens it with every female still pregnant in it, so the order stays open across the
 * rounds and shows how far the season went. A season is the pregnancies of one service order,
 * wherever its females were moved since; a pregnancy of no service order belongs to its batch.
 *
 * Everything happens in one transaction: if a calving fails, no order changes and none is created.
 * Every female sent has her outcome — a registration leaves nothing pending for her.
 */
final class RegisterBirthsUseCase
{
    public function __construct(
        private readonly IBirthOrderRepository $repository,
        private readonly BirthSeasonOrders $seasons,
        private readonly BirthOrderRosterBuilder $roster,
        private readonly BirthOrderSubmissionBuilder $submissions,
        private readonly ProcessPar01SubmissionUseCase $processPar01
    ) {
    }

    /**
     * @param array<int, BirthFieldData> $fieldDataByMotherId
     * @return list<array{order: BirthOrderEntity, result: array<string, mixed>, created: bool}> the orders opened now first, then the existing ones
     *
     * @throws BirthOrderDomainException
     * @throws Par01ValidationException
     * @throws DomainException
     */
    public function __invoke(EmitBirthOrderDTO $dto, array $fieldDataByMotherId, ?array $weighingIncident = null): array
    {
        $unresolved = array_filter(
            $dto->motherIds,
            fn (int $id) => !($fieldDataByMotherId[$id] ?? null)?->hasOutcome()
        );

        if ($unresolved !== []) {
            throw BirthOrderDomainException::domainError(
                count($unresolved) . ' vientre(s) sin resultado: en un registro de partos cada vientre dice qué pasó. Quitá los que todavía no parieron.',
                'OUTCOME_MISSING'
            );
        }

        return DB::transaction(function () use ($dto, $fieldDataByMotherId, $weighingIncident): array {
            [$heldByCode, $freeBySeason] = $this->splitByOpenOrder($dto);
            $opened = [];

            foreach ($freeBySeason as $season) {
                ['order' => $order, 'created' => $created] = $this->seasons->orderFor(
                    $season,
                    $dto->companyId,
                    $dto->requestedByUserId,
                    $dto->periodStart,
                    $dto->responsable,
                    $dto->observations,
                    $dto->employeeId
                );
                $code = $order->getCode();

                if ($created) {
                    $opened[$code] = true;
                }

                $heldByCode[$code] = [...($heldByCode[$code] ?? []), ...$season['mother_ids']];
            }

            $registered = [];
            foreach ($heldByCode as $code => $motherIds) {
                $registered[] = $this->registerInOrder($code, $motherIds, isset($opened[$code]), $dto, $fieldDataByMotherId, $weighingIncident);
            }

            usort($registered, static fn (array $a, array $b): int => (int) $b['created'] <=> (int) $a['created']);

            return $registered;
        });
    }

    /**
     * @return array{0: array<string, list<int>>, 1: array<string, array{service_order_id: ?int, service_order_code: ?string, batch_id: ?int, mother_ids: list<int>, tags: list<string>}>}
     *         the held mothers by order code, and the free ones by calving season
     *
     * @throws BirthOrderDomainException
     */
    private function splitByOpenOrder(EmitBirthOrderDTO $dto): array
    {
        $openMothers = $this->repository->openMothers($dto->companyId);
        $heldByCode = [];
        $free = [];

        foreach ($dto->motherIds as $motherId) {
            $code = $openMothers[$motherId] ?? null;

            if ($code === null) {
                $free[] = $motherId;
            } else {
                $heldByCode[$code][] = $motherId;
            }
        }

        if ($free === []) {
            return [$heldByCode, []];
        }

        // Pregnant females of the company whose service is closed: before any order is touched.
        $facts = $this->roster->assertPregnantFemales($free, $dto->companyId);

        return [$heldByCode, $this->seasons->group(array_intersect_key($facts, array_flip($free)))];
    }

    /**
     * @param list<int> $motherIds
     * @param array<int, BirthFieldData> $fieldDataByMotherId
     * @return array{order: BirthOrderEntity, result: array<string, mixed>, created: bool}
     */
    private function registerInOrder(string $code, array $motherIds, bool $created, EmitBirthOrderDTO $dto, array $fieldDataByMotherId, ?array $weighingIncident): array
    {
        $order = $this->repository->findByCode($code, $dto->companyId) ?? throw BirthOrderDomainException::notFound();

        $result = ($this->processPar01)($this->submissions->fromOrder(
            $order,
            $created ? Par01SubmissionDTO::ORIGIN_REGISTRATION : Par01SubmissionDTO::ORIGIN_SCREEN,
            $dto->requestedByUserId,
            array_intersect_key($fieldDataByMotherId, array_flip($motherIds)),
            weighingIncident: $weighingIncident,
            completedByEmployeeId: $dto->completedByEmployeeId
        ));

        return ['order' => $this->reload($order, $dto->companyId), 'result' => $result, 'created' => $created];
    }

    private function reload(BirthOrderEntity $order, int $companyId): BirthOrderEntity
    {
        return $this->repository->findById((int) $order->getId(), $companyId) ?? throw BirthOrderDomainException::notFound();
    }
}

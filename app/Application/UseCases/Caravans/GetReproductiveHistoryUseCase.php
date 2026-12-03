<?php

declare(strict_types=1);

namespace App\Application\UseCases\Caravans;

use App\Core\Access\Permission;
use App\Core\Enums\AnimalSex;
use App\Core\Interfaces\IAccessControl;
use App\Core\Interfaces\ICaravanRepository;
use App\Core\Interfaces\ICompanyContext;
use App\Core\Interfaces\IReproductiveHistoryReader;

/**
 * A female's reproductive history next to her state today: every service she was in with its
 * verdict, and every pregnancy with how it ended. The state reads from it (a calf lost is told
 * apart from a service failed), so both go together.
 */
final class GetReproductiveHistoryUseCase
{
    public function __construct(
        private readonly ICompanyContext $companyContext,
        private readonly ICaravanRepository $caravanRepository,
        private readonly IAccessControl $accessControl,
        private readonly IReproductiveHistoryReader $reader,
    ) {
    }

    /**
     * Null when the caravan is not of the active company.
     *
     * @return array{caravan: array{id: int, identification: ?string, label: string, sex: ?string}, allowed: bool, state: array{code: string, label: string, milk_until: ?string, calf_lost_on: ?string}|null, events: list<array<string, mixed>>}|null
     */
    public function __invoke(int $caravanId): ?array
    {
        $companyId = $this->companyContext->getCompanyId();
        $caravan = $this->caravanRepository->findById($caravanId);

        if ($companyId === null || $caravan === null || $caravan->getCompanyId() !== $companyId) {
            return null;
        }

        $allowed = $this->accessControl->can(
            Permission::BREEDING_SERVICES_VIEW,
            Permission::BREEDING_DIAGNOSIS_VIEW,
            Permission::BREEDING_BIRTHS_VIEW,
            Permission::BREEDING_WEANING_VIEW
        );
        $isFemale = $caravan->getSex() === AnimalSex::FEMALE;
        $state = $caravan->getPhysiologicalState();

        return [
            'caravan' => [
                'id' => (int) $caravan->getId(),
                'identification' => $caravan->findIdentification()?->getValue(),
                'label' => $caravan->label(),
                'sex' => $caravan->getSex()?->value,
            ],
            'allowed' => $allowed,
            'state' => $isFemale ? [
                'code' => $state->value,
                'label' => $state->label(),
                'milk_until' => $caravan->calfLossMilkUntil(),
                'calf_lost_on' => $caravan->latestCalfLoss()?->getEndDate(),
            ] : null,
            'events' => $allowed && $isFemale ? $this->reader->forCaravan($caravanId, $companyId) : [],
        ];
    }
}

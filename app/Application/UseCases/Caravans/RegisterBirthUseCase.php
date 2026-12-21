<?php

declare(strict_types=1);

namespace App\Application\UseCases\Caravans;

use App\Application\DTOs\RegisterBirthDTO;
use App\Core\Entities\CaravanEntity;
use App\Core\Entities\LineageEntity;
use App\Core\Enums\AnimalCategory;
use App\Core\Enums\AnimalSex;
use App\Core\Enums\SireIdentificationMethod;
use App\Core\Exceptions\DomainException;
use App\Core\Interfaces\IAnimalCategoryRepository;
use App\Core\Interfaces\IBirthOrderRepository;
use App\Core\Interfaces\ICaravanRepository;
use App\Core\Interfaces\ICaravanLineageRepository;
use App\Core\Interfaces\ISemenSireRepository;
use App\Core\ValueObjects\CaravanNumber;
use App\Core\ValueObjects\FemaleReproductiveDetails;
use App\Core\ValueObjects\SireEntry;
use App\Core\Services\BatchWeightService;
use App\Application\DTOs\RecordCaravanWeightDTO;
use Illuminate\Support\Facades\DB;
use App\Core\Enums\BatchWeightCause;
use App\Application\Services\Paternity\SireCheck;
use App\Application\Services\FirstCalvingPromotion;
use App\Application\Services\CalfBreedRecorder;
use App\Core\Enums\CategoryChangeCause;


final class RegisterBirthUseCase
{
    public function __construct(
        private readonly ICaravanRepository $caravanRepository,
        private readonly ICaravanLineageRepository $lineageRepository,
        private readonly RecordCaravanWeightUseCase $recordCaravanWeightUseCase,
        private readonly BatchWeightService $batchWeightService,
        private readonly IAnimalCategoryRepository $animalCategoryRepository,
        private readonly IBirthOrderRepository $birthOrderRepository,
        private readonly SireCheck $sireCheck,
        private readonly FirstCalvingPromotion $firstCalving,
        private readonly ISemenSireRepository $semenSireRepository,
        private readonly CalfBreedRecorder $breedRecorder
    ) {
    }

    /**
     * @param bool $recalculateBatchWeight false when the caller registers many calvings and
     *        recalculates each batch once at the end (PAR-01), instead of once per calf.
     */
    public function __invoke(RegisterBirthDTO $dto, bool $recalculateBatchWeight = true): CaravanEntity
    {
        return DB::transaction(function () use ($dto, $recalculateBatchWeight) {
            // 1. Validate mother
            $mother = $this->caravanRepository->findById($dto->motherId);
            if ($mother === null) {
                throw new DomainException("La madre especificada con ID {$dto->motherId} no existe.");
            }
            if ($mother->getSex() !== AnimalSex::FEMALE) {
                throw new DomainException("El animal especificado como madre debe ser hembra.");
            }

            // The calf is born where its mother is. The batch the caller sent is only a fallback for
            // a mother that is in no batch.
            $calfBatchId = $mother->getBatchId() ?? $dto->batchId;

            // 2. Resolve active gestation first
            $activeGestation = null;
            if ($dto->gestationId !== null) {
                foreach ($mother->getGestations() as $gestation) {
                    if ($gestation->getId() === $dto->gestationId) {
                        $activeGestation = $gestation;
                        break;
                    }
                }
            } else {
                $activeGestation = $mother->getActiveGestation();
            }

            // Whatever the path that got here: the calving season starts once the service is closed.
            if ($activeGestation?->isCurrent()) {
                $serviceOrder = $this->birthOrderRepository->mothersInOpenServiceOrder([$dto->motherId], (int) $mother->getCompanyId())[$dto->motherId] ?? null;
                if ($serviceOrder !== null) {
                    throw new DomainException(
                        "La hembra quedó preñada en la orden de servicio {$serviceOrder['code']}, que sigue abierta. Cerrala antes de registrar el parto."
                    );
                }
            }

            // 3. Validate and resolve father (caravan bull or external semen sire, SG1)
            $fatherId = $dto->fatherId;
            $fatherIdentification = null;
            $semenSireId = $dto->semenSireId;
            $semenSireName = null;
            $sireMethod = null;

            if ($fatherId !== null && $semenSireId !== null) {
                throw new DomainException('Indicá un solo padre: caravana o padre de semen, no ambos.');
            }

            if ($semenSireId !== null) {
                $semenSire = $this->semenSireRepository->findById($semenSireId, (int) $mother->getCompanyId());
                if ($semenSire === null) {
                    throw new DomainException("El padre de semen especificado con ID {$semenSireId} no existe.");
                }
                if ($semenSire->caravanId !== null) {
                    // SG1: own bull resolves to its caravan.
                    $fatherId = $semenSire->caravanId;
                    $semenSireId = null;
                } else {
                    $semenSireName = $semenSire->name;
                    $sireMethod = SireIdentificationMethod::OPERATIONAL->value;
                }
            }

            if ($fatherId !== null) {
                $father = $this->caravanRepository->findById($fatherId);
                if ($father === null) {
                    throw new DomainException("El padre especificado con ID {$fatherId} no existe.");
                }
                if ($father->getSex() !== AnimalSex::MALE) {
                    throw new DomainException("El animal especificado como padre debe ser macho.");
                }
                $refusal = $this->sireCheck->check($fatherId, $dto->birthDate)['refusal'];
                if ($refusal !== null) {
                    throw new DomainException($refusal);
                }
                $fatherIdentification = $father->getIdentification()->getValue();
            } elseif ($semenSireId === null && $activeGestation !== null) {
                // Only a confirmed sire is inherited: an unconfirmed candidate, even the only one,
                // leaves the calf waiting for its paternity to be confirmed.
                $confirmedSire = $activeGestation->getConfirmedSire();
                if ($confirmedSire !== null) {
                    if ($confirmedSire->getSireId() !== null) {
                        $fatherId = $confirmedSire->getSireId();
                        $fatherIdentification = $confirmedSire->getSireIdentification();
                    } elseif ($confirmedSire->getSemenSireId() !== null) {
                        $semenSireId = $confirmedSire->getSemenSireId();
                        $semenSireName = $confirmedSire->getSireIdentification();
                        $sireMethod = SireIdentificationMethod::OPERATIONAL->value;
                    }
                }
            }

            // 4. The calf may be tagged days later: the tag is checked only when one was given.
            // Being born here (it gets a lineage below) is what lets it exist without one.
            $calfNumber = $dto->calfIdentification !== null ? new CaravanNumber($dto->calfIdentification) : null;
            if ($calfNumber !== null && $this->caravanRepository->findByIdentification($calfNumber) !== null) {
                throw new DomainException("Ya existe un animal con la identificación '{$dto->calfIdentification}' en esta compañía.");
            }

            $calfSex = AnimalSex::from($dto->calfSex);
            $calfCategory = $dto->calfCategory !== null ? AnimalCategory::tryFrom($dto->calfCategory) : null;
            if ($calfCategory === null) {
                $calfCategory = AnimalCategory::TERNERO;
            }

            // Resolve calf category ID
            $terneroCatEntity = $this->animalCategoryRepository->findByCode('TERNERO');
            $calfCategoryId = $terneroCatEntity?->getId();

            // Initialize female details for the calf if it is a female
            $calfReproductiveDetails = null;
            if ($calfSex === AnimalSex::FEMALE) {
                $calfReproductiveDetails = new FemaleReproductiveDetails(true, $calfCategory);
            }

            // 5. Create and save Calf Entity
            $calfEntity = new CaravanEntity(
                id: null,
                identification: $calfNumber,
                teeth: $dto->calfTeeth,
                entryWeight: $dto->calfWeight,
                exitWeight: null,
                breedId: $dto->calfBreedId,
                breedName: null,
                colorId: $dto->calfColorId,
                colorName: null,
                sex: $calfSex,
                entryDate: new \DateTime($dto->birthDate),
                createdAt: null,
                batchId: $calfBatchId,
                companyId: $mother->getCompanyId(),
                batchName: null,
                currentWeight: $dto->calfWeight,
                reproductiveDetails: $calfReproductiveDetails,
                gestations: [],
                lineage: null,
                categoryId: $calfCategoryId,
                // Tagged at birth when the tag came with the calving.
                taggedAt: $calfNumber !== null ? $dto->birthDate : null
            );

            $savedCalf = $this->caravanRepository->save($calfEntity);

            // 6. Close gestation for the mother and confirm sire
            if ($activeGestation !== null) {
                $activeGestation->closeGestation(
                    success: true,
                    endDate: $dto->birthDate,
                    notes: "Closed via birth registration of calf ID: {$savedCalf->getId()}."
                );

                if ($fatherId !== null && $fatherIdentification !== null) {
                    if ($activeGestation->hasSireKey("caravan:{$fatherId}")) {
                        $activeGestation->confirmSire($fatherId);
                    } else {
                        $activeGestation->addSire(new SireEntry(
                            $fatherId,
                            $fatherIdentification,
                            true
                        ));
                    }
                } elseif ($semenSireId !== null && $semenSireName !== null) {
                    if ($activeGestation->hasSireKey("sire:{$semenSireId}")) {
                        $activeGestation->confirmSemenSire($semenSireId);
                    } else {
                        $activeGestation->addSire(new SireEntry(
                            null,
                            $semenSireName,
                            true,
                            $semenSireId
                        ));
                    }
                }
            }

            // 7. Create and save Lineage
            $lineageEntity = new LineageEntity(
                id: null,
                caravanId: $savedCalf->getId(),
                motherId: $mother->getId(),
                motherIdentification: $mother->getIdentification()->getValue(),
                fatherId: $fatherId,
                fatherIdentification: $fatherIdentification,
                gestationId: $activeGestation?->getId(),
                birthDate: $dto->birthDate,
                isNursing: true,
                sireAssignedAt: $sireMethod !== null ? new \DateTimeImmutable() : null,
                sireIdentificationMethod: $sireMethod,
                semenSireId: $semenSireId,
                semenSireName: $semenSireName
            );

            $this->lineageRepository->save($lineageEntity);

            // 7b. The breed: proposed from the parents, or the one that came with the calving (D7).
            $this->breedRecorder->recordAtBirth((int) $savedCalf->getId(), (int) $mother->getCompanyId(), $dto->calfBreedId);

            // Update Mother state to empty
            $motherReproductiveDetails = $mother->getReproductiveDetails();
            $arrivalCategory = $motherReproductiveDetails !== null 
                ? $motherReproductiveDetails->getArrivalCategory() 
                : AnimalCategory::VACA;

            $mother->recordFemaleDetails(new FemaleReproductiveDetails(true, $arrivalCategory));
            $savedMother = $this->caravanRepository->save($mother);

            // 8. She calved: a heifer becomes Vaca · Rodeo General, with the event in her history.
            $this->firstCalving->promote($savedMother, CategoryChangeCause::CALVING, $dto->birthDate, $activeGestation?->getId(), null);

            // 8. Record initial weight in caravan_weights if provided
            $weightRecorded = false;
            if ($dto->calfWeight !== null) {
                ($this->recordCaravanWeightUseCase)(new RecordCaravanWeightDTO(
                    $savedCalf->getId(),
                    $dto->calfWeight,
                    $dto->birthDate,
                    "Initial birth weight",
                    \App\Core\Enums\WeighingTypeCode::BIRTH,
                    source: \App\Core\Enums\WeighingSource::BIRTH
                ));
                $weightRecorded = true;
            }

            // 9. Recalculate Batch weight for the calf's batch
            if ($weightRecorded && $recalculateBatchWeight) {
                // A newborn grows the set: for this series that is a change of composition.
                $this->batchWeightService->recalculateBatchWeight($calfBatchId, BatchWeightCause::MOVEMENT_IN);
            }

            // Reload calf with lineage relations
            return $this->caravanRepository->findById($savedCalf->getId());
        });
    }
}

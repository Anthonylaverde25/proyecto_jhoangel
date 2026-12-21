<?php

declare(strict_types=1);

namespace App\Application\UseCases\Paternity;

use App\Application\DTOs\Paternity\ConfirmPaternityDTO;
use App\Application\Services\Paternity\PaternityCandidates;
use App\Application\Services\Paternity\SireCheck;
use App\Application\UseCases\Caravans\RecalculateBreedCompositionUseCase;
use App\Core\Enums\AnimalSex;
use App\Core\Exceptions\PaternityException;
use App\Core\Interfaces\ICaravanRepository;
use App\Core\Interfaces\IPaternityRepository;
use App\Core\Interfaces\ISemenSireRepository;
use Illuminate\Support\Facades\DB;

/**
 * The user confirms the sire of pending calves, all or none: the sire goes to each calf's lineage
 * with how he was identified, and becomes the confirmed sire of its gestation. A sire outside the
 * candidates of the service is kept with a warning; one that could not be the father (the calf
 * itself, a calf, castrated or too young at the conception) is refused. External semen sires
 * are saved in semen_sire_id, while own-bull semen resolves to its caravan (SG1).
 */
final class ConfirmPaternitiesUseCase
{
    public function __construct(
        private readonly IPaternityRepository $repository,
        private readonly PaternityCandidates $candidates,
        private readonly ICaravanRepository $caravanRepository,
        private readonly SireCheck $sireCheck,
        private readonly ISemenSireRepository $semenSireRepository,
        private readonly RecalculateBreedCompositionUseCase $recalculateBreed
    ) {
    }

    /**
     * @param list<ConfirmPaternityDTO> $confirmations
     * @return array{confirmed: int, warnings: list<array{calf_id: int, message: string}>}
     *
     * @throws PaternityException
     */
    public function __invoke(array $confirmations, int $companyId): array
    {
        $calfIds = array_map(static fn (ConfirmPaternityDTO $c): int => $c->calfId, $confirmations);
        $calves = [];
        foreach ($this->candidates->attach($this->repository->findCalves($companyId, calfIds: $calfIds), $companyId) as $calf) {
            $calves[$calf['calf_id']] = $calf;
        }

        $errors = [];
        $warnings = [];
        $seen = [];
        $resolved = [];
        foreach ($confirmations as $index => $confirmation) {
            $calf = $calves[$confirmation->calfId] ?? null;
            $calfField = "confirmations.{$index}.calf_id";
            $fatherField = "confirmations.{$index}.father_id";

            if ($calf === null) {
                $errors[$calfField] = ['La cría no existe o no tiene registro de nacimiento.'];
                continue;
            }
            $tag = $calf['calf_identification'] ?? "hijo de {$calf['mother_identification']}";
            if (isset($seen[$confirmation->calfId])) {
                $errors[$calfField] = ["La cría {$tag} está repetida en la carga."];
                continue;
            }
            $seen[$confirmation->calfId] = true;
            if ($calf['father_id'] !== null || ($calf['semen_sire_id'] ?? null) !== null) {
                $errors[$calfField] = ["La cría {$tag} ya tiene padre confirmado."];
                continue;
            }

            if (($confirmation->fatherId === null) === ($confirmation->semenSireId === null)) {
                $errors[$fatherField] = ['Elegí un solo padre: caravana o padre de semen.'];
                continue;
            }

            $fatherId = $confirmation->fatherId;
            $semenSireId = $confirmation->semenSireId;
            $semenLabel = null;

            if ($semenSireId !== null) {
                $semenSire = $this->semenSireRepository->findById($semenSireId, $companyId);
                if ($semenSire === null) {
                    $errors["confirmations.{$index}.semen_sire_id"] = ['El padre de semen elegido no existe.'];
                    continue;
                }
                if ($semenSire->caravanId !== null) {
                    // SG1: own bull resolves to its caravan.
                    $fatherId = $semenSire->caravanId;
                    $semenSireId = null;
                } else {
                    $semenLabel = $semenSire->name;
                }
            }

            if ($fatherId !== null) {
                $father = $this->caravanRepository->findById($fatherId);
                if ($father === null || $father->getCompanyId() !== $companyId) {
                    $errors[$fatherField] = ['El padre elegido no existe.'];
                    continue;
                }
                if ($father->getSex() !== AnimalSex::MALE) {
                    $errors[$fatherField] = ["{$father->getIdentification()->getValue()} no es macho: no puede ser padre."];
                    continue;
                }

                $sire = $this->sireCheck->check($fatherId, $calf['birth_date'], $confirmation->calfId, $companyId);
                if ($sire['refusal'] !== null) {
                    $errors[$fatherField] = [$sire['refusal']];
                    continue;
                }
                if ($sire['notice'] !== null) {
                    $warnings[] = ['calf_id' => $confirmation->calfId, 'message' => $sire['notice']];
                }

                $candidateCaravanIds = array_values(array_filter(array_column($calf['candidates'], 'id')));
                if (!in_array($fatherId, $candidateCaravanIds, true)) {
                    $warnings[] = [
                        'calf_id' => $confirmation->calfId,
                        'message' => "{$father->getIdentification()->getValue()} no estaba entre los toros del servicio de {$tag}: se confirmó igual.",
                    ];
                }
            } else {
                $candidateSemenIds = array_values(array_filter(array_column($calf['candidates'], 'semen_sire_id')));
                if (!in_array($semenSireId, $candidateSemenIds, true)) {
                    $warnings[] = [
                        'calf_id' => $confirmation->calfId,
                        'message' => "{$semenLabel} no estaba entre los padres del servicio de {$tag}: se confirmó igual.",
                    ];
                }
            }

            $resolved[] = [
                'calf_id' => $confirmation->calfId,
                'father_id' => $fatherId,
                'semen_sire_id' => $semenSireId,
                'method' => $confirmation->method->value,
                'notes' => $confirmation->notes,
                'gestation_id' => $calves[$confirmation->calfId]['gestation_id'],
            ];
        }

        if ($errors !== []) {
            throw PaternityException::many($errors);
        }

        DB::transaction(function () use ($resolved, $companyId): void {
            foreach ($resolved as $row) {
                $this->repository->confirm(
                    $row['calf_id'],
                    $row['father_id'],
                    $row['method'],
                    $row['notes'],
                    $row['gestation_id'],
                    $row['semen_sire_id']
                );
            }

            // With the sire known, the calves' breed and that of their descendants (3.3, D6).
            ($this->recalculateBreed)(array_column($resolved, 'calf_id'), $companyId);
        });

        return ['confirmed' => count($resolved), 'warnings' => $warnings];
    }
}

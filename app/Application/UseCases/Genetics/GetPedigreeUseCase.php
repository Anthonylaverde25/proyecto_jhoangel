<?php

declare(strict_types=1);

namespace App\Application\UseCases\Genetics;

use App\Application\Services\Genetics\PendingPaternityEvaluator;
use App\Core\Enums\InbreedingRisk;
use App\Core\Interfaces\IPedigreeRepository;
use App\Core\Services\Genetics\BloodlineAnalyzer;
use App\Core\Services\Genetics\KinshipCalculator;
use App\Core\Services\Genetics\PedigreeCompleteness;
use App\Core\ValueObjects\Genetics\InbreedingResult;

final class GetPedigreeUseCase
{
    public function __construct(
        private readonly IPedigreeRepository $pedigreeRepository,
        private readonly PendingPaternityEvaluator $pendingPaternityEvaluator,
        private readonly BloodlineAnalyzer $bloodlineAnalyzer,
        private readonly PedigreeCompleteness $completeness,
    ) {
    }

    /**
     * @return ?array<string, mixed> null when the caravan does not exist in the active company
     */
    public function __invoke(int $caravanId, int $companyId, int $generations = 3): ?array
    {
        $generations = max(1, min(6, $generations));
        $graph = $this->pedigreeRepository->graphForCompany($companyId);
        $animal = $graph->get("caravan:{$caravanId}");

        if ($animal === null) {
            return null;
        }

        $calculator = new KinshipCalculator($graph, $this->completeness);
        $pendingPaternity = null;

        if ($animal->fatherKey === null && !$animal->hasCrossCompanyParent) {
            $attached = $this->pendingPaternityEvaluator->loadByCalfId($companyId, [$caravanId]);
            if (isset($attached[$caravanId])) {
                $pendingPaternity = $this->pendingPaternityEvaluator->evaluateForCalf(
                    $animal,
                    $attached[$caravanId],
                    $graph,
                    $calculator,
                );
            }
        }

        if ($pendingPaternity !== null) {
            $risk = InbreedingRisk::PENDING_PATERNITY;
            $inbreeding = new InbreedingResult(
                f: null,
                risk: $risk,
                riskLabel: $risk->riskLabel(),
                fieldAction: $risk->fieldAction(),
                isLowerBound: true,
                commonAncestors: [],
            );
        } else {
            $inbreeding = $calculator->inbreedingResult($animal->nodeKey);
        }

        return [
            'animal' => [
                'id' => $animal->id,
                'identification' => $animal->identification,
                'label' => $animal->label,
                'is_tagged' => $animal->isTagged,
                'sex' => $animal->sex,
                'birth_date' => $animal->birthDate,
                'breed' => $animal->breed,
                'category' => $animal->category,
                'subcategory' => $animal->subcategory,
                'status' => $animal->status->value,
                'in_herd' => $animal->inHerd,
                'death_date' => $animal->deathDate,
                'exit_date' => $animal->exitDate,
                'exit_order_code' => $animal->exitOrderCode,
                'batch_id' => $animal->batchId,
                'batch_name' => $animal->batchName,
                'farm_name' => $animal->farmName,
            ],
            'ancestors' => $graph->ancestors($animal->nodeKey, $generations),
            'bloodline' => $this->bloodlineAnalyzer->analyze($animal->nodeKey, $graph, $pendingPaternity !== null),
            'inbreeding' => $inbreeding->toArray(),
            'completeness' => $this->completeness->analyze($animal->nodeKey, $graph, $generations),
            'pending_paternity' => $pendingPaternity,
        ];
    }
}

<?php

declare(strict_types=1);

namespace App\Application\UseCases\Genetics;

use App\Core\Enums\InbreedingRisk;
use App\Core\Interfaces\IPedigreeRepository;
use App\Core\Services\Genetics\KinshipCalculator;
use App\Core\Services\Genetics\PedigreeCompleteness;

final class GetKinshipUseCase
{
    public function __construct(
        private readonly IPedigreeRepository $pedigreeRepository,
        private readonly PedigreeCompleteness $completeness,
    ) {
    }

    /**
     * @return ?array<string, mixed> null when either animal does not exist in the active company
     */
    public function __invoke(int $aId, int $bId, int $companyId): ?array
    {
        $graph = $this->pedigreeRepository->graphForCompany($companyId);
        $nodeA = $graph->get("caravan:{$aId}");
        $nodeB = $graph->get("caravan:{$bId}");

        if ($nodeA === null || $nodeB === null) {
            return null;
        }

        $compA = $this->completeness->analyze($nodeA->nodeKey, $graph);
        $compB = $this->completeness->analyze($nodeB->nodeKey, $graph);
        $g1A = $compA['known_by_generation'][0] ?? 0;
        $g1B = $compB['known_by_generation'][0] ?? 0;
        $isLowerBound = $compA['index_5g'] < 100.0 || $compB['index_5g'] < 100.0;

        $calculator = new KinshipCalculator($graph, $this->completeness);

        if ($aId === $bId) {
            $phi = $calculator->kinship($nodeA->nodeKey, $nodeA->nodeKey);
            $kinship = round($phi * 100.0, 4);
            $hasSufficientPedigree = true;
            $relationshipLabel = 'Mismo animal';
            $offspringInbreeding = null;
            $commonAncestors = [];
        } else {
            $phi = $calculator->kinship($nodeA->nodeKey, $nodeB->nodeKey);
            $oppositeSex = $nodeA->sex !== null && $nodeB->sex !== null && $nodeA->sex !== $nodeB->sex;

            if ($phi <= 0.0 && ($g1A === 0 || $g1B === 0)) {
                $hasSufficientPedigree = false;
                $kinship = null;
                $relationshipLabel = 'Pedigrí insuficiente';
                $commonAncestors = [];
                $offspringInbreeding = $oppositeSex ? [
                    'f' => null,
                    'risk' => InbreedingRisk::UNKNOWN->value,
                    'risk_label' => InbreedingRisk::UNKNOWN->riskLabel(),
                    'field_action' => InbreedingRisk::UNKNOWN->fieldAction(),
                ] : null;
            } else {
                $hasSufficientPedigree = true;
                $kinship = round($phi * 100.0, 4);
                $relationshipLabel = $calculator->relationshipLabel($nodeA->nodeKey, $nodeB->nodeKey, $phi);
                $commonAncestors = $phi > 0.0 ? $calculator->commonAncestors($nodeA->nodeKey, $nodeB->nodeKey) : [];

                if ($oppositeSex) {
                    $sireKey = $nodeA->sex === 'M' ? $nodeA->nodeKey : $nodeB->nodeKey;
                    $damKey = $nodeA->sex === 'H' ? $nodeA->nodeKey : $nodeB->nodeKey;
                    $offResult = $calculator->offspringInbreedingResult($sireKey, $damKey);
                    $offspringInbreeding = [
                        'f' => $offResult->f,
                        'risk' => $offResult->risk->value,
                        'risk_label' => $offResult->riskLabel,
                        'field_action' => $offResult->fieldAction,
                    ];
                } else {
                    $offspringInbreeding = null;
                }
            }
        }

        return [
            'a' => [
                'id' => $nodeA->id,
                'identification' => $nodeA->identification,
                'label' => $nodeA->label,
                'sex' => $nodeA->sex,
                'breed' => $nodeA->breed,
                'status' => $nodeA->status->value,
                'completeness_index_5g' => $compA['index_5g'],
            ],
            'b' => [
                'id' => $nodeB->id,
                'identification' => $nodeB->identification,
                'label' => $nodeB->label,
                'sex' => $nodeB->sex,
                'breed' => $nodeB->breed,
                'status' => $nodeB->status->value,
                'completeness_index_5g' => $compB['index_5g'],
            ],
            'kinship' => $kinship,
            'has_sufficient_pedigree' => $hasSufficientPedigree,
            'is_lower_bound' => $isLowerBound,
            'relationship_label' => $relationshipLabel,
            'offspring_inbreeding' => $offspringInbreeding,
            'common_ancestors' => $commonAncestors,
        ];
    }
}

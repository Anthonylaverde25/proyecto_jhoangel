<?php

declare(strict_types=1);

namespace App\Application\UseCases\Genetics;

use App\Application\Services\Genetics\PendingPaternityEvaluator;
use App\Core\Enums\InbreedingRisk;
use App\Core\Enums\VitalStatus;
use App\Core\Interfaces\IPedigreeRepository;
use App\Core\Services\Genetics\KinshipCalculator;
use App\Core\Services\Genetics\PedigreeCompleteness;
use App\Core\ValueObjects\Genetics\PedigreeNode;

final class GetDescendantsUseCase
{
    public function __construct(
        private readonly IPedigreeRepository $pedigreeRepository,
        private readonly PendingPaternityEvaluator $pendingPaternityEvaluator,
        private readonly PedigreeCompleteness $completeness,
    ) {
    }

    /**
     * @return ?array<string, mixed> null when the caravan does not exist in the active company
     */
    public function __invoke(int $caravanId, int $companyId, int $generations = 2): ?array
    {
        $generations = max(1, min(6, $generations));
        $graph = $this->pedigreeRepository->graphForCompany($companyId);
        $animal = $graph->get("caravan:{$caravanId}");

        if ($animal === null) {
            return null;
        }

        $calculator = new KinshipCalculator($graph, $this->completeness);
        $tree = $graph->descendants($animal->nodeKey, $generations);
        $attachedPending = $this->pendingPaternityEvaluator->loadByCalfId($companyId);

        $descendantsPayload = [];
        /** @var array<int, array<int, PedigreeNode>> $uniqueByGen */
        $uniqueByGen = [];
        for ($g = 1; $g <= $generations; $g++) {
            $uniqueByGen[$g] = [];
        }
        /** @var array<int, PedigreeNode> $uniqueAll */
        $uniqueAll = [];

        foreach ($tree['rows'] as $row) {
            /** @var PedigreeNode $node */
            $node = $row['node'];
            /** @var PedigreeNode $parentInTree */
            $parentInTree = $row['parent_in_tree'];
            /** @var ?PedigreeNode $mate */
            $mate = $row['mate'];
            $gen = (int) $row['generation'];

            if ($node->id !== null) {
                $uniqueByGen[$gen][$node->id] = $node;
                $uniqueAll[$node->id] = $node;
            }

            $hasPending = $node->fatherKey === null
                && $node->id !== null
                && isset($attachedPending[$node->id])
                && ($attachedPending[$node->id]['candidates'] ?? []) !== [];

            $sireStatus = match (true) {
                $node->fatherKey !== null => 'CONFIRMED',
                $hasPending => 'PENDING',
                default => 'UNKNOWN',
            };

            if ($hasPending) {
                $inbreedingBlock = [
                    'f' => null,
                    'risk' => InbreedingRisk::PENDING_PATERNITY->value,
                    'risk_label' => InbreedingRisk::PENDING_PATERNITY->riskLabel(),
                ];
            } else {
                $inb = $calculator->inbreedingResult($node->nodeKey);
                $inbreedingBlock = [
                    'f' => $inb->f,
                    'risk' => $inb->risk->value,
                    'risk_label' => $inb->riskLabel,
                ];
            }

            $descendantsPayload[] = [
                'generation' => $gen,
                'tree_path' => $row['tree_path'],
                'id' => $node->id,
                'identification' => $node->identification,
                'label' => $node->label,
                'is_tagged' => $node->isTagged,
                'sex' => $node->sex,
                'birth_date' => $node->birthDate,
                'breed' => $node->breed,
                'category' => $node->category,
                'status' => $node->status->value,
                'death_date' => $node->deathDate,
                'exit_date' => $node->exitDate,
                'in_herd' => $node->inHerd,
                'batch_id' => $node->batchId,
                'batch_name' => $node->batchName,
                'parent_in_tree_id' => $parentInTree->id,
                'parent_in_tree_label' => $parentInTree->label,
                'mate' => $mate !== null ? [
                    'node_type' => $mate->nodeType,
                    'id' => $mate->id,
                    'semen_sire_id' => $mate->semenSireId,
                    'identification' => $mate->identification,
                    'label' => $mate->label,
                    'sex' => $mate->sex,
                ] : null,
                'sire_status' => $sireStatus,
                'is_nursing' => $node->isNursing,
                'inbreeding' => $inbreedingBlock,
            ];
        }

        $children = $uniqueByGen[1] ?? [];
        $childrenInHerd = 0;
        $sonsInHerd = 0;
        $daughtersInHerd = 0;
        $childrenDead = 0;
        $childrenExited = 0;
        $childrenExternal = 0;
        $untaggedChildren = 0;
        $daughtersByBatch = [];
        $offspringByBatch = [];

        foreach ($children as $child) {
            if (!$child->isTagged) {
                $untaggedChildren++;
            }

            match ($child->status) {
                VitalStatus::IN_HERD => $childrenInHerd++,
                VitalStatus::DEAD => $childrenDead++,
                VitalStatus::EXITED => $childrenExited++,
                VitalStatus::EXTERNAL => $childrenExternal++,
            };

            if ($child->inHerd) {
                $isMale = $child->sex === 'M';
                $isFemale = $child->sex === 'H';
                if ($isMale) {
                    $sonsInHerd++;
                } elseif ($isFemale) {
                    $daughtersInHerd++;
                }

                if ($child->batchId !== null) {
                    $bId = $child->batchId;
                    $bName = $child->batchName ?? "Lote #{$bId}";

                    if (!isset($offspringByBatch[$bId])) {
                        $offspringByBatch[$bId] = [
                            'batch_id' => $bId,
                            'batch' => $bName,
                            'females' => 0,
                            'males' => 0,
                            'total' => 0,
                        ];
                    }
                    $offspringByBatch[$bId]['total']++;
                    if ($isFemale) {
                        $offspringByBatch[$bId]['females']++;
                        if (!isset($daughtersByBatch[$bId])) {
                            $daughtersByBatch[$bId] = [
                                'batch_id' => $bId,
                                'batch' => $bName,
                                'count' => 0,
                            ];
                        }
                        $daughtersByBatch[$bId]['count']++;
                    } elseif ($isMale) {
                        $offspringByBatch[$bId]['males']++;
                    }
                }
            }
        }

        $daughtersByBatchList = array_values($daughtersByBatch);
        usort($daughtersByBatchList, static fn (array $a, array $b): int => $b['count'] <=> $a['count']);

        $offspringByBatchList = array_values($offspringByBatch);
        usort($offspringByBatchList, static fn (array $a, array $b): int => $b['total'] <=> $a['total']);

        $byGeneration = [];
        foreach ($uniqueByGen as $gen => $nodes) {
            $byGeneration[(string) $gen] = count($nodes);
        }

        $pendingAsCandidateCount = $animal->sex === 'M'
            ? $this->pendingPaternityEvaluator->countAsCandidate($caravanId, $attachedPending)
            : 0;

        return [
            'animal' => [
                'id' => $animal->id,
                'identification' => $animal->identification,
                'label' => $animal->label,
                'is_tagged' => $animal->isTagged,
                'sex' => $animal->sex,
                'breed' => $animal->breed,
                'category' => $animal->category,
                'status' => $animal->status->value,
                'batch_id' => $animal->batchId,
                'batch_name' => $animal->batchName,
            ],
            'descendants' => $descendantsPayload,
            'summary' => [
                'total_descendants' => count($uniqueAll),
                'by_generation' => (object) $byGeneration,
                'children_total' => count($children),
                'children_in_herd' => $childrenInHerd,
                'sons_in_herd' => $sonsInHerd,
                'daughters_in_herd' => $daughtersInHerd,
                'children_dead' => $childrenDead,
                'children_exited' => $childrenExited,
                'children_external' => $childrenExternal,
                'grandchildren_total' => count($uniqueByGen[2] ?? []),
                'untagged_children' => $untaggedChildren,
                'pending_paternity_as_candidate_count' => $pendingAsCandidateCount,
                'has_more_generations' => $tree['has_more_generations'],
                'daughters_by_batch' => $daughtersByBatchList,
                'offspring_by_batch' => $offspringByBatchList,
            ],
        ];
    }
}

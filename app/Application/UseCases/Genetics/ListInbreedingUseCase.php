<?php

declare(strict_types=1);

namespace App\Application\UseCases\Genetics;

use App\Application\Services\Genetics\PendingPaternityEvaluator;
use App\Core\Enums\InbreedingRisk;
use App\Core\Interfaces\IPedigreeRepository;
use App\Core\Services\Genetics\KinshipCalculator;
use App\Core\Services\Genetics\PedigreeCompleteness;
use App\Core\ValueObjects\Genetics\PedigreeGraph;
use App\Core\ValueObjects\Genetics\PedigreeNode;

final class ListInbreedingUseCase
{
    public function __construct(
        private readonly IPedigreeRepository $pedigreeRepository,
        private readonly PendingPaternityEvaluator $pendingPaternityEvaluator,
        private readonly PedigreeCompleteness $completeness,
    ) {
    }

    /**
     * @param array{
     *     batch_id?: ?int,
     *     sex?: ?string,
     *     category_id?: ?int,
     *     risk?: ?string,
     *     search?: ?string,
     *     in_herd_only?: bool,
     *     page?: int,
     *     per_page?: int
     * } $filters
     * @return array<string, mixed>
     */
    public function __invoke(int $companyId, array $filters = []): array
    {
        $graph = $this->pedigreeRepository->graphForCompany($companyId);
        $calculator = new KinshipCalculator($graph, $this->completeness);
        $attachedPending = $this->pendingPaternityEvaluator->loadByCalfId($companyId);

        $inHerdOnly = (bool) ($filters['in_herd_only'] ?? true);
        $batchId = $filters['batch_id'] ?? null;
        $sex = isset($filters['sex']) ? strtoupper((string) $filters['sex']) : null;
        $categoryId = $filters['category_id'] ?? null;
        $riskFilter = isset($filters['risk']) ? strtoupper((string) $filters['risk']) : null;
        $search = isset($filters['search']) ? trim((string) $filters['search']) : '';
        $compactSearch = $search !== '' ? (string) preg_replace('/[^A-Z0-9]/', '', mb_strtoupper($search)) : '';

        $page = max(1, (int) ($filters['page'] ?? 1));
        $perPage = min(200, max(1, (int) ($filters['per_page'] ?? 50)));

        $byRisk = [];
        foreach (InbreedingRisk::cases() as $case) {
            $byRisk[$case->value] = 0;
        }

        $matchedRows = [];
        $withLineage = 0;
        $knownFCount = 0;
        $sumF = 0.0;
        $alertCount = 0;

        foreach ($graph->allNodes() as $node) {
            if ($node->nodeType !== PedigreeNode::TYPE_CARAVAN || $node->id === null) {
                continue;
            }
            if ($inHerdOnly && !$node->inHerd) {
                continue;
            }
            if ($batchId !== null && $node->batchId !== (int) $batchId) {
                continue;
            }
            if ($sex !== null && $node->sex !== $sex) {
                continue;
            }
            if ($categoryId !== null && $node->categoryId !== (int) $categoryId) {
                continue;
            }

            $fatherNode = $node->fatherKey !== null ? $graph->get($node->fatherKey) : null;
            $motherNode = $node->motherKey !== null ? $graph->get($node->motherKey) : null;

            if ($search !== '' && !$this->matchesSearch($node, $fatherNode, $motherNode, $search, $compactSearch)) {
                continue;
            }

            $pending = null;
            if ($node->fatherKey === null && !$node->hasCrossCompanyParent && isset($attachedPending[$node->id])) {
                $pending = $this->pendingPaternityEvaluator->evaluateForCalf(
                    $node,
                    $attachedPending[$node->id],
                    $graph,
                    $calculator,
                );
            }

            if ($pending !== null) {
                $risk = InbreedingRisk::PENDING_PATERNITY;
                $f = null;
                $riskLabel = $risk->riskLabel();
                $fMin = $pending['f_min'];
                $fMax = $pending['f_max'];
            } else {
                $inb = $calculator->inbreedingResult($node->nodeKey);
                $risk = $inb->risk;
                $f = $inb->f;
                $riskLabel = $inb->riskLabel;
                $fMin = null;
                $fMax = null;
            }

            if ($riskFilter !== null && $risk->value !== $riskFilter) {
                continue;
            }

            $comp = $this->completeness->analyze($node->nodeKey, $graph);
            $byRisk[$risk->value]++;
            if ($fatherNode !== null || $motherNode !== null) {
                $withLineage++;
            }
            if ($f !== null) {
                $knownFCount++;
                $sumF += $f;
            }
            if ($risk === InbreedingRisk::HIGH || $risk === InbreedingRisk::CRITICAL) {
                $alertCount++;
            }

            $matchedRows[] = [
                'id' => $node->id,
                'identification' => $node->identification,
                'label' => $node->label,
                'is_tagged' => $node->isTagged,
                'sex' => $node->sex,
                'breed' => $node->breed,
                'category' => $node->category,
                'category_id' => $node->categoryId,
                'status' => $node->status->value,
                'in_herd' => $node->inHerd,
                'batch_id' => $node->batchId,
                'batch' => $node->batchName,
                'sire_identification_method' => $node->sireIdentificationMethod !== null
                    ? strtoupper($node->sireIdentificationMethod)
                    : null,
                'father' => $this->parentRef($fatherNode),
                'mother' => $this->parentRef($motherNode),
                'f' => $f,
                'risk' => $risk->value,
                'risk_label' => $riskLabel,
                'completeness_index_5g' => $comp['index_5g'],
                'tree_depth' => $comp['max_depth_known'],
                'offspring_count' => count($graph->childrenOf($node->nodeKey)),
                'f_min' => $fMin,
                'f_max' => $fMax,
            ];
        }

        // Highest known inbreeding first, then pending paternity, then unknown, then tag/id.
        usort($matchedRows, static function (array $a, array $b): int {
            $fa = $a['f'] ?? ($a['risk'] === InbreedingRisk::PENDING_PATERNITY->value ? -0.5 : -1.0);
            $fb = $b['f'] ?? ($b['risk'] === InbreedingRisk::PENDING_PATERNITY->value ? -0.5 : -1.0);
            $cmp = $fb <=> $fa;
            if ($cmp !== 0) {
                return $cmp;
            }

            $tagCmp = strcmp((string) ($a['label'] ?? ''), (string) ($b['label'] ?? ''));
            if ($tagCmp !== 0) {
                return $tagCmp;
            }

            return $a['id'] <=> $b['id'];
        });

        $total = count($matchedRows);
        $lastPage = max(1, (int) ceil($total / $perPage));
        $offset = ($page - 1) * $perPage;
        $pagedData = array_slice($matchedRows, $offset, $perPage);

        return [
            'data' => array_values($pagedData),
            'summary' => [
                'total' => $total,
                'with_lineage' => $withLineage,
                'known_f_count' => $knownFCount,
                'avg_f' => $knownFCount > 0 ? round($sumF / $knownFCount, 2) : null,
                'alert_count' => $alertCount,
                'by_risk' => $byRisk,
            ],
            'meta' => [
                'current_page' => $page,
                'last_page' => $lastPage,
                'per_page' => $perPage,
                'total' => $total,
            ],
        ];
    }

    /**
     * @return ?array{node_type: string, id: ?int, semen_sire_id: ?int, identification: ?string, label: string}
     */
    private function parentRef(?PedigreeNode $node): ?array
    {
        if ($node === null) {
            return null;
        }

        return [
            'node_type' => $node->nodeType,
            'id' => $node->id,
            'semen_sire_id' => $node->semenSireId,
            'identification' => $node->identification,
            'label' => $node->label,
        ];
    }

    private function matchesSearch(
        PedigreeNode $node,
        ?PedigreeNode $father,
        ?PedigreeNode $mother,
        string $search,
        string $compactSearch,
    ): bool {
        $needle = mb_strtolower($search);
        $fields = [
            $node->identification,
            $node->label,
            $node->breed,
            $node->category,
            $node->batchName,
            $father?->label,
            $mother?->label,
        ];

        foreach ($fields as $field) {
            if ($field !== null && str_contains(mb_strtolower($field), $needle)) {
                return true;
            }
        }

        if ($compactSearch !== '' && $node->identification !== null) {
            $compactTag = (string) preg_replace('/[^A-Z0-9]/', '', mb_strtoupper($node->identification));
            if (str_contains($compactTag, $compactSearch)) {
                return true;
            }
        }

        return false;
    }
}

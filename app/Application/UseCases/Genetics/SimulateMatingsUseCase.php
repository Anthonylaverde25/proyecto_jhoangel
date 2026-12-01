<?php

declare(strict_types=1);

namespace App\Application\UseCases\Genetics;

use App\Core\Enums\InbreedingRisk;
use App\Core\Interfaces\IPedigreeRepository;
use App\Core\Services\Genetics\KinshipCalculator;
use App\Core\Services\Genetics\PedigreeCompleteness;
use App\Core\ValueObjects\Genetics\PedigreeNode;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class SimulateMatingsUseCase
{
    public function __construct(
        private readonly IPedigreeRepository $pedigreeRepository,
        private readonly PedigreeCompleteness $completeness,
    ) {
    }

    /**
     * @param int[] $bullIds
     * @param int[]|null $femaleIds
     * @return array<string, mixed>
     */
    public function __invoke(
        int $companyId,
        array $bullIds,
        ?int $batchId = null,
        ?array $femaleIds = null,
    ): array {
        $graph = $this->pedigreeRepository->graphForCompany($companyId);
        $calculator = new KinshipCalculator($graph, $this->completeness);

        $bulls = [];
        foreach ($bullIds as $bullId) {
            $bull = $graph->get("caravan:{$bullId}");
            if ($bull === null || $bull->sex !== 'M') {
                throw ValidationException::withMessages([
                    'bull_ids' => ["El toro ID {$bullId} no existe o no es macho en esta empresa."],
                ]);
            }
            $bulls[] = $bull;
        }

        $females = $this->resolveFemales($companyId, $graph->allNodes(), $batchId, $femaleIds);

        $summary = [
            'pairs' => 0,
            'critical' => 0,
            'high' => 0,
            'moderate' => 0,
            'very_low' => 0,
            'none' => 0,
            'unknown' => 0,
        ];
        $riskyPairs = [];
        $matrix = [];

        foreach ($females as $female) {
            $byBull = [];
            $bestBullId = null;
            $bestF = null;

            foreach ($bulls as $bull) {
                $res = $calculator->offspringInbreedingResult($bull->nodeKey, $female->nodeKey);
                $hasSufficientPedigree = $res->risk !== InbreedingRisk::UNKNOWN;
                $phi = $hasSufficientPedigree && $res->f !== null ? $res->f / 100.0 : 0.0;
                $relLabel = $hasSufficientPedigree
                    ? $calculator->relationshipLabel($bull->nodeKey, $female->nodeKey, $phi)
                    : 'Pedigrí insuficiente';

                $byBull[(string) $bull->id] = [
                    'f' => $res->f,
                    'risk' => $res->risk->value,
                    'risk_label' => $res->riskLabel,
                    'field_action' => $res->fieldAction,
                    'is_lower_bound' => $res->isLowerBound,
                    'has_sufficient_pedigree' => $hasSufficientPedigree,
                    'relationship_label' => $relLabel,
                    'common_ancestors' => $res->commonAncestors,
                ];

                $summary['pairs']++;
                $summaryKey = strtolower($res->risk->value);
                if (isset($summary[$summaryKey])) {
                    $summary[$summaryKey]++;
                }

                if ($res->f !== null && ($bestF === null || $res->f < $bestF)) {
                    $bestF = $res->f;
                    $bestBullId = $bull->id;
                }

                if (in_array($res->risk, [InbreedingRisk::MODERATE, InbreedingRisk::HIGH, InbreedingRisk::CRITICAL], true)) {
                    $riskyPairs[] = [
                        'bull_id' => $bull->id,
                        'bull_label' => $bull->label,
                        'female_id' => $female->id,
                        'female_label' => $female->label,
                        'f' => $res->f,
                        'risk' => $res->risk->value,
                        'risk_label' => $res->riskLabel,
                        'relationship_label' => $relLabel,
                    ];
                }
            }

            $matrix[] = [
                'female_id' => $female->id,
                'female' => $female->identification,
                'label' => $female->label,
                'breed' => $female->breed,
                'category' => $female->category,
                'batch_id' => $female->batchId,
                'batch_name' => $female->batchName,
                'by_bull' => (object) $byBull,
                'best_bull_id' => $bestBullId,
            ];
        }

        usort($riskyPairs, static fn (array $a, array $b): int => ($b['f'] ?? 0.0) <=> ($a['f'] ?? 0.0));

        $bullBattery = [];
        $bullCount = count($bulls);
        for ($i = 0; $i < $bullCount; $i++) {
            for ($j = $i + 1; $j < $bullCount; $j++) {
                $a = $bulls[$i];
                $b = $bulls[$j];
                $compA = $this->completeness->analyze($a->nodeKey, $graph);
                $compB = $this->completeness->analyze($b->nodeKey, $graph);
                $g1A = $compA['known_by_generation'][0] ?? 0;
                $g1B = $compB['known_by_generation'][0] ?? 0;
                $phi = $calculator->kinship($a->nodeKey, $b->nodeKey);

                $insufficient = $phi <= 0.0 && ($g1A === 0 || $g1B === 0);
                $bullBattery[] = [
                    'bull_a_id' => $a->id,
                    'bull_a_label' => $a->label,
                    'bull_b_id' => $b->id,
                    'bull_b_label' => $b->label,
                    'kinship' => $insufficient ? null : round($phi * 100.0, 4),
                    'has_sufficient_pedigree' => !$insufficient,
                    'relationship_label' => $insufficient
                        ? 'Pedigrí insuficiente'
                        : $calculator->relationshipLabel($a->nodeKey, $b->nodeKey, $phi),
                ];
            }
        }

        return [
            'bulls' => array_map(static fn (PedigreeNode $b): array => [
                'id' => $b->id,
                'identification' => $b->identification,
                'label' => $b->label,
                'breed' => $b->breed,
                'category' => $b->category,
                'status' => $b->status->value,
                'batch_id' => $b->batchId,
                'batch_name' => $b->batchName,
            ], $bulls),
            'matrix' => $matrix,
            'risky_pairs' => $riskyPairs,
            'bull_battery' => $bullBattery,
            'summary' => $summary,
        ];
    }

    /**
     * @param array<string, PedigreeNode> $allNodes
     * @param int[]|null $femaleIds
     * @return list<PedigreeNode>
     */
    private function resolveFemales(int $companyId, array $allNodes, ?int $batchId, ?array $femaleIds): array
    {
        if ($batchId !== null) {
            $exists = DB::table('batches')
                ->where('company_id', $companyId)
                ->where('id', $batchId)
                ->exists();
            if (!$exists) {
                throw ValidationException::withMessages([
                    'batch_id' => ["El lote ID {$batchId} no existe en esta empresa."],
                ]);
            }

            $females = [];
            foreach ($allNodes as $node) {
                if (
                    $node->nodeType === PedigreeNode::TYPE_CARAVAN
                    && $node->batchId === $batchId
                    && $node->sex === 'H'
                    && $node->inHerd
                ) {
                    $females[] = $node;
                }
            }

            usort($females, static function (PedigreeNode $a, PedigreeNode $b): int {
                $cmp = strcmp((string) ($a->identification ?? ''), (string) ($b->identification ?? ''));
                if ($cmp !== 0) {
                    return $cmp;
                }

                return ($a->id ?? 0) <=> ($b->id ?? 0);
            });

            return $females;
        }

        $females = [];
        foreach ($femaleIds ?? [] as $femaleId) {
            $node = $allNodes["caravan:{$femaleId}"] ?? null;
            if ($node === null || $node->sex !== 'H') {
                throw ValidationException::withMessages([
                    'female_ids' => ["La hembra ID {$femaleId} no existe o no es hembra en esta empresa."],
                ]);
            }
            $females[] = $node;
        }

        return $females;
    }
}

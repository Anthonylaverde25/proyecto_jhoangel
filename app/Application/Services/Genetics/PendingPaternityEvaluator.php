<?php

declare(strict_types=1);

namespace App\Application\Services\Genetics;

use App\Application\Services\Paternity\PaternityCandidates;
use App\Core\Interfaces\IPaternityRepository;
use App\Core\Services\Genetics\KinshipCalculator;
use App\Core\ValueObjects\Genetics\PedigreeGraph;
use App\Core\ValueObjects\Genetics\PedigreeNode;

/**
 * Evaluates pending paternity candidates and their projected inbreeding range [f_min, f_max]
 * using the existing PaternityCandidates service as the single source of truth.
 */
final class PendingPaternityEvaluator
{
    public function __construct(
        private readonly IPaternityRepository $paternityRepository,
        private readonly PaternityCandidates $paternityCandidates,
    ) {
    }

    /**
     * @param int[]|null $calfIds
     * @return array<int, array<string, mixed>> calf_id => attached row with candidates
     */
    public function loadByCalfId(int $companyId, ?array $calfIds = null): array
    {
        $rows = $this->paternityRepository->findCalves($companyId, calfIds: $calfIds);
        if ($rows === []) {
            return [];
        }

        $attached = $this->paternityCandidates->attach($rows, $companyId);
        $byCalfId = [];
        foreach ($attached as $row) {
            $byCalfId[(int) $row['calf_id']] = $row;
        }

        return $byCalfId;
    }

    /**
     * @param array<string, mixed> $attachedRow
     * @return ?array{
     *     gestation_id: ?int,
     *     service_order_id: ?int,
     *     service_order_code: ?string,
     *     f_min: ?float,
     *     f_max: ?float,
     *     candidates: list<array<string, mixed>>
     * }
     */
    public function evaluateForCalf(
        PedigreeNode $calf,
        array $attachedRow,
        PedigreeGraph $graph,
        KinshipCalculator $calculator,
    ): ?array {
        $candidates = $attachedRow['candidates'] ?? [];
        if ($candidates === []) {
            return null;
        }

        $evaluated = [];
        $fValues = [];

        foreach ($candidates as $cand) {
            $isSemen = ($cand['type'] ?? 'caravan') === 'semen_sire';
            $candKey = $isSemen
                ? "sire:{$cand['semen_sire_id']}"
                : "caravan:{$cand['id']}";
            $candNode = $graph->get($candKey);

            if ($calf->motherKey !== null && $candNode !== null) {
                $result = $calculator->offspringInbreedingResult($candKey, $calf->motherKey);
                $f = $result->f;
                $risk = $result->risk->value;
                $riskLabel = $result->riskLabel;
            } else {
                $f = null;
                $risk = \App\Core\Enums\InbreedingRisk::UNKNOWN->value;
                $riskLabel = \App\Core\Enums\InbreedingRisk::UNKNOWN->riskLabel();
            }

            if ($f !== null) {
                $fValues[] = $f;
            }

            $evaluated[] = [
                'node_type' => $isSemen ? PedigreeNode::TYPE_SEMEN_SIRE : PedigreeNode::TYPE_CARAVAN,
                'id' => $cand['id'],
                'semen_sire_id' => $cand['semen_sire_id'],
                'identification' => $isSemen ? null : ($candNode?->identification ?? (string) $cand['identification']),
                'label' => $candNode?->label ?? (string) $cand['identification'],
                'compatible_by_date' => $cand['compatible_by_date'],
                'f' => $f,
                'risk' => $risk,
                'risk_label' => $riskLabel,
            ];
        }

        return [
            'gestation_id' => $attachedRow['gestation_id'],
            'service_order_id' => $attachedRow['service_order_id'],
            'service_order_code' => $attachedRow['service_order_code'],
            'f_min' => $fValues !== [] ? min($fValues) : null,
            'f_max' => $fValues !== [] ? max($fValues) : null,
            'candidates' => $evaluated,
        ];
    }

    /**
     * Counts how many pending-paternity calves list a given caravan bull as a candidate.
     *
     * @param array<int, array<string, mixed>> $attachedByCalfId
     */
    public function countAsCandidate(int $bullCaravanId, array $attachedByCalfId): int
    {
        $count = 0;
        foreach ($attachedByCalfId as $row) {
            foreach ($row['candidates'] ?? [] as $cand) {
                if (($cand['type'] ?? 'caravan') === 'caravan' && (int) $cand['id'] === $bullCaravanId) {
                    $count++;
                    break;
                }
            }
        }

        return $count;
    }
}

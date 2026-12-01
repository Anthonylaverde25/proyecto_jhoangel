<?php

declare(strict_types=1);

namespace App\Core\Services\Genetics;

use App\Core\ValueObjects\Genetics\PedigreeGraph;
use App\Core\ValueObjects\Genetics\PedigreeNode;

/**
 * Computes direct paternal/maternal lines, founder blood shares, known/unknown blood percentages,
 * and observed breed composition without ever re-normalizing missing gaps to 100%.
 */
final class BloodlineAnalyzer
{
    /**
     * @return array{
     *     sire_status: string,
     *     sire_identification_method: ?string,
     *     has_cross_company_parent: bool,
     *     paternal_line: array{depth_known: int, founder_label: ?string, founder_breed: ?string, path: list<string>},
     *     maternal_line: array{depth_known: int, founder_label: ?string, founder_breed: ?string, path: list<string>},
     *     founders: list<array<string, mixed>>,
     *     known_blood_pct: float,
     *     unknown_origin_pct: float,
     *     breed_composition: array{method: string, known_pct: float, unknown_pct: float, breakdown: list<array{breed: string, pct: float}>}
     * }
     */
    public function analyze(string $nodeKey, PedigreeGraph $graph, bool $hasPendingPaternity = false): array
    {
        $node = $graph->get($nodeKey);
        if ($node === null) {
            return $this->emptyResult(false);
        }

        [$fatherKey, $motherKey] = $graph->parentsOf($nodeKey);
        $sireStatus = $this->resolveSireStatus($fatherKey, $graph, $hasPendingPaternity);

        $paternalLine = $this->traceDirectLine($fatherKey, true, $graph);
        $maternalLine = $this->traceDirectLine($motherKey, false, $graph);

        /** @var array<string, array{node: PedigreeNode, share: float, paternal: bool, maternal: bool, min_gen: int, paths: int}> $founders */
        $founders = [];
        $unknownShare = 0.0;

        $walk = function (
            ?string $parentKey,
            int $gen,
            string $topBranch,
            array $visited,
        ) use (&$walk, &$founders, &$unknownShare, $graph): void {
            $share = 0.5 ** $gen;

            if ($parentKey === null || $gen > PedigreeGraph::MAX_DEPTH || isset($visited[$parentKey])) {
                $unknownShare += $share;

                return;
            }

            $parentNode = $graph->get($parentKey);
            if ($parentNode === null) {
                $unknownShare += $share;

                return;
            }

            [$gpSire, $gpDam] = $graph->parentsOf($parentKey);
            if ($gpSire === null && $gpDam === null) {
                if (!isset($founders[$parentKey])) {
                    $founders[$parentKey] = [
                        'node' => $parentNode,
                        'share' => 0.0,
                        'paternal' => false,
                        'maternal' => false,
                        'min_gen' => $gen,
                        'paths' => 0,
                    ];
                }
                $founders[$parentKey]['share'] += $share;
                if ($topBranch === 'PATERNAL') {
                    $founders[$parentKey]['paternal'] = true;
                } else {
                    $founders[$parentKey]['maternal'] = true;
                }
                if ($gen < $founders[$parentKey]['min_gen']) {
                    $founders[$parentKey]['min_gen'] = $gen;
                }
                $founders[$parentKey]['paths']++;

                return;
            }

            $nextVisited = $visited + [$parentKey => true];
            $walk($gpSire, $gen + 1, $topBranch, $nextVisited);
            $walk($gpDam, $gen + 1, $topBranch, $nextVisited);
        };

        $rootVisited = [$nodeKey => true];
        $walk($fatherKey, 1, 'PATERNAL', $rootVisited);
        $walk($motherKey, 1, 'MATERNAL', $rootVisited);

        $founderRows = [];
        $knownBloodRaw = 0.0;
        /** @var array<string, float> $breedShares */
        $breedShares = [];

        foreach ($founders as $entry) {
            $fNode = $entry['node'];
            $knownBloodRaw += $entry['share'];
            $branch = match (true) {
                $entry['paternal'] && $entry['maternal'] => 'BOTH',
                $entry['paternal'] => 'PATERNAL',
                default => 'MATERNAL',
            };

            if ($fNode->breed !== null && trim($fNode->breed) !== '') {
                $breedShares[$fNode->breed] = ($breedShares[$fNode->breed] ?? 0.0) + $entry['share'];
            }

            $founderRows[] = [
                'node_type' => $fNode->nodeType,
                'id' => $fNode->id,
                'semen_sire_id' => $fNode->semenSireId,
                'identification' => $fNode->identification,
                'label' => $fNode->label,
                'sex' => $fNode->sex,
                'breed' => $fNode->breed,
                'status' => $fNode->status->value,
                'blood_share_pct' => round($entry['share'] * 100.0, 2),
                'branch' => $branch,
                'min_generation' => $entry['min_gen'],
                'paths_count' => $entry['paths'],
            ];
        }

        usort($founderRows, static function (array $a, array $b): int {
            $cmp = $b['blood_share_pct'] <=> $a['blood_share_pct'];
            if ($cmp !== 0) {
                return $cmp;
            }

            return $a['min_generation'] <=> $b['min_generation'];
        });

        $knownBloodPct = round($knownBloodRaw * 100.0, 2);
        $unknownOriginPct = round(max(0.0, 100.0 - $knownBloodPct), 2);

        $breakdown = [];
        $breedKnownRaw = 0.0;
        foreach ($breedShares as $breed => $rawShare) {
            $breedKnownRaw += $rawShare;
            $breakdown[] = [
                'breed' => $breed,
                'pct' => round($rawShare * 100.0, 2),
            ];
        }
        usort($breakdown, static fn (array $a, array $b): int => $b['pct'] <=> $a['pct']);

        $breedKnownPct = round($breedKnownRaw * 100.0, 2);
        $breedUnknownPct = round(max(0.0, 100.0 - $breedKnownPct), 2);

        return [
            'sire_status' => $sireStatus,
            'sire_identification_method' => $node->sireIdentificationMethod !== null
                ? strtoupper($node->sireIdentificationMethod)
                : null,
            'has_cross_company_parent' => $node->hasCrossCompanyParent,
            'paternal_line' => $paternalLine,
            'maternal_line' => $maternalLine,
            'founders' => $founderRows,
            'known_blood_pct' => $knownBloodPct,
            'unknown_origin_pct' => $unknownOriginPct,
            'breed_composition' => [
                'method' => 'FOUNDER_ANCESTORS',
                'known_pct' => $breedKnownPct,
                'unknown_pct' => $breedUnknownPct,
                'breakdown' => $breakdown,
            ],
        ];
    }

    private function resolveSireStatus(?string $fatherKey, PedigreeGraph $graph, bool $hasPendingPaternity): string
    {
        if ($fatherKey !== null) {
            $father = $graph->get($fatherKey);
            if ($father !== null) {
                return $father->nodeType === PedigreeNode::TYPE_SEMEN_SIRE
                    ? 'CONFIRMED_SEMEN_SIRE'
                    : 'CONFIRMED_CARAVAN';
            }
        }

        return $hasPendingPaternity ? 'PENDING_PATERNITY' : 'UNKNOWN';
    }

    /**
     * @return array{depth_known: int, founder_label: ?string, founder_breed: ?string, path: list<string>}
     */
    private function traceDirectLine(?string $startKey, bool $followPaternal, PedigreeGraph $graph): array
    {
        $path = [];
        $visited = [];
        $currentKey = $startKey;
        $lastNode = null;

        while ($currentKey !== null && !isset($visited[$currentKey]) && count($path) < PedigreeGraph::MAX_DEPTH) {
            $node = $graph->get($currentKey);
            if ($node === null) {
                break;
            }
            $visited[$currentKey] = true;
            $path[] = $node->label;
            $lastNode = $node;

            [$sire, $dam] = $graph->parentsOf($currentKey);
            $currentKey = $followPaternal ? $sire : $dam;
        }

        return [
            'depth_known' => count($path),
            'founder_label' => $lastNode?->label,
            'founder_breed' => $lastNode?->breed,
            'path' => $path,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function emptyResult(bool $hasCrossCompanyParent): array
    {
        return [
            'sire_status' => 'UNKNOWN',
            'sire_identification_method' => null,
            'has_cross_company_parent' => $hasCrossCompanyParent,
            'paternal_line' => [
                'depth_known' => 0,
                'founder_label' => null,
                'founder_breed' => null,
                'path' => [],
            ],
            'maternal_line' => [
                'depth_known' => 0,
                'founder_label' => null,
                'founder_breed' => null,
                'path' => [],
            ],
            'founders' => [],
            'known_blood_pct' => 0.0,
            'unknown_origin_pct' => 100.0,
            'breed_composition' => [
                'method' => 'FOUNDER_ANCESTORS',
                'known_pct' => 0.0,
                'unknown_pct' => 100.0,
                'breakdown' => [],
            ],
        ];
    }
}

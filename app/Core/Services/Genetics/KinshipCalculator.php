<?php

declare(strict_types=1);

namespace App\Core\Services\Genetics;

use App\Core\Enums\InbreedingRisk;
use App\Core\ValueObjects\Genetics\InbreedingResult;
use App\Core\ValueObjects\Genetics\PedigreeGraph;

/**
 * Exact recursive coancestry / kinship calculator using topological rank descent.
 * Computes phi(a, b), Wright's inbreeding F_X = phi(sire, dam), and strictly disjoint common-ancestor paths.
 */
final class KinshipCalculator
{
    public const MAX_DEPTH = PedigreeGraph::MAX_DEPTH;

    /** @var array<string, float> */
    private array $kinshipMemo = [];

    /** @var array<string, float> */
    private array $inbreedingMemo = [];

    private PedigreeCompleteness $completeness;

    public function __construct(
        private readonly PedigreeGraph $graph,
        ?PedigreeCompleteness $completeness = null,
    ) {
        $this->completeness = $completeness ?? new PedigreeCompleteness();
    }

    /**
     * Coancestry coefficient phi(a, b) as a fraction in [0.0, 1.0].
     */
    public function kinship(?string $aKey, ?string $bKey, int $depth = 0): float
    {
        if ($aKey === null || $bKey === null || $depth > self::MAX_DEPTH) {
            return 0.0;
        }

        if (!$this->graph->has($aKey) || !$this->graph->has($bKey)) {
            return 0.0;
        }

        if ($aKey === $bKey) {
            return 0.5 * (1.0 + $this->inbreeding($aKey, $depth + 1));
        }

        $cacheKey = $aKey < $bKey ? "{$aKey}|{$bKey}" : "{$bKey}|{$aKey}";
        if (isset($this->kinshipMemo[$cacheKey])) {
            return $this->kinshipMemo[$cacheKey];
        }

        // Topological rank guarantees the higher-rank node can never be an ancestor of the other.
        [$old, $young] = $this->graph->rankOf($aKey) >= $this->graph->rankOf($bKey)
            ? [$bKey, $aKey]
            : [$aKey, $bKey];

        [$sire, $dam] = $this->graph->parentsOf($young);
        $phi = 0.5 * (
            $this->kinship($old, $sire, $depth + 1) +
            $this->kinship($old, $dam, $depth + 1)
        );

        if ($depth === 0 || $depth < 12) {
            $this->kinshipMemo[$cacheKey] = $phi;
        }

        return $phi;
    }

    /**
     * Exact inbreeding coefficient F_x as a fraction in [0.0, 1.0].
     */
    public function inbreeding(string $nodeKey, int $depth = 0): float
    {
        if ($depth > self::MAX_DEPTH || !$this->graph->has($nodeKey)) {
            return 0.0;
        }

        if (isset($this->inbreedingMemo[$nodeKey])) {
            return $this->inbreedingMemo[$nodeKey];
        }

        [$sire, $dam] = $this->graph->parentsOf($nodeKey);
        if ($sire === null || $dam === null) {
            return $this->inbreedingMemo[$nodeKey] = 0.0;
        }

        $f = $this->kinship($sire, $dam, $depth + 1);
        if ($depth === 0 || $depth < 12) {
            $this->inbreedingMemo[$nodeKey] = $f;
        }

        return $f;
    }

    /**
     * Full inbreeding breakdown for an existing animal in the graph.
     */
    public function inbreedingResult(string $nodeKey): InbreedingResult
    {
        [$sire, $dam] = $this->graph->parentsOf($nodeKey);
        $comp = $this->completeness->analyze($nodeKey, $this->graph);
        $isLowerBound = $comp['index_5g'] < 100.0;

        if ($sire === null || $dam === null) {
            $risk = InbreedingRisk::UNKNOWN;

            return new InbreedingResult(
                f: null,
                risk: $risk,
                riskLabel: $risk->riskLabel(),
                fieldAction: $risk->fieldAction(),
                isLowerBound: true,
                commonAncestors: [],
            );
        }

        $rawF = $this->inbreeding($nodeKey);
        $fPercent = round($rawF * 100.0, 4);
        $risk = InbreedingRisk::fromCoefficient($fPercent, true);
        $commonAncestors = $rawF > 0.0 ? $this->commonAncestors($sire, $dam) : [];

        return new InbreedingResult(
            f: $fPercent,
            risk: $risk,
            riskLabel: $risk->riskLabel($fPercent),
            fieldAction: $risk->fieldAction(),
            isLowerBound: $isLowerBound,
            commonAncestors: $commonAncestors,
        );
    }

    /**
     * Projected offspring inbreeding when mating `$sireKey` x `$damKey`.
     * Enforces D10 strict semantics: if phi == 0 and either parent has G1 == 0, returns UNKNOWN (f = null).
     */
    public function offspringInbreedingResult(string $sireKey, string $damKey): InbreedingResult
    {
        $compSire = $this->completeness->analyze($sireKey, $this->graph);
        $compDam = $this->completeness->analyze($damKey, $this->graph);
        $g1Sire = $compSire['known_by_generation'][0] ?? 0;
        $g1Dam = $compDam['known_by_generation'][0] ?? 0;
        $isLowerBound = $compSire['index_5g'] < 100.0 || $compDam['index_5g'] < 100.0;

        $phi = $this->kinship($sireKey, $damKey);

        if ($phi <= 0.0 && ($g1Sire === 0 || $g1Dam === 0)) {
            $risk = InbreedingRisk::UNKNOWN;

            return new InbreedingResult(
                f: null,
                risk: $risk,
                riskLabel: $risk->riskLabel(),
                fieldAction: $risk->fieldAction(),
                isLowerBound: true,
                commonAncestors: [],
            );
        }

        $fPercent = round($phi * 100.0, 4);
        $risk = InbreedingRisk::fromCoefficient($fPercent, true);
        $commonAncestors = $phi > 0.0 ? $this->commonAncestors($sireKey, $damKey) : [];

        return new InbreedingResult(
            f: $fPercent,
            risk: $risk,
            riskLabel: $risk->riskLabel($fPercent),
            fieldAction: $risk->fieldAction(),
            isLowerBound: $isLowerBound,
            commonAncestors: $commonAncestors,
        );
    }

    /**
     * Enumerates strictly disjoint path pairs from `$sireKey` and `$damKey` to each common ancestor A,
     * computing Sum (0.5)^(n1 + n2 + 1) * (1 + F_A) so Sum(contribution) == F_X.
     *
     * @return list<array{
     *     node_type: string,
     *     id: ?int,
     *     semen_sire_id: ?int,
     *     identification: ?string,
     *     label: string,
     *     paternal_generations: list<int>,
     *     maternal_generations: list<int>,
     *     contribution: float
     * }>
     */
    public function commonAncestors(string $sireKey, string $damKey): array
    {
        if (!$this->graph->has($sireKey) || !$this->graph->has($damKey)) {
            return [];
        }

        $sirePathsByAncestor = $this->collectSimplePaths($sireKey);
        $damPathsByAncestor = $this->collectSimplePaths($damKey);

        $results = [];
        foreach ($sirePathsByAncestor as $ancestorKey => $pPaths) {
            if (!isset($damPathsByAncestor[$ancestorKey])) {
                continue;
            }
            $mPaths = $damPathsByAncestor[$ancestorKey];
            $ancestorNode = $this->graph->get($ancestorKey);
            if ($ancestorNode === null) {
                continue;
            }

            $fa = $this->inbreeding($ancestorKey);
            $rawContrib = 0.0;
            $pGens = [];
            $mGens = [];

            foreach ($pPaths as $pPath) {
                $n1 = count($pPath) - 1;
                $pPrefix = array_flip(array_slice($pPath, 0, -1));

                foreach ($mPaths as $mPath) {
                    $n2 = count($mPath) - 1;
                    $mPrefix = array_slice($mPath, 0, -1);

                    // Strictly disjoint: only the terminal ancestor A may appear in both paths.
                    $disjoint = true;
                    foreach ($mPrefix as $nodeOnM) {
                        if (isset($pPrefix[$nodeOnM])) {
                            $disjoint = false;
                            break;
                        }
                    }

                    if (!$disjoint) {
                        continue;
                    }

                    $rawContrib += (0.5 ** ($n1 + $n2 + 1)) * (1.0 + $fa);
                    $pGens[$n1] = $n1;
                    $mGens[$n2] = $n2;
                }
            }

            if ($rawContrib <= 0.0) {
                continue;
            }

            $pList = array_values($pGens);
            $mList = array_values($mGens);
            sort($pList);
            sort($mList);

            $results[] = [
                'node_type' => $ancestorNode->nodeType,
                'id' => $ancestorNode->id,
                'semen_sire_id' => $ancestorNode->semenSireId,
                'identification' => $ancestorNode->identification,
                'label' => $ancestorNode->label,
                'paternal_generations' => $pList,
                'maternal_generations' => $mList,
                'contribution' => round($rawContrib * 100.0, 4),
            ];
        }

        usort($results, fn (array $a, array $b): int => $b['contribution'] <=> $a['contribution']);

        return $results;
    }

    public function relationshipLabel(string $aKey, string $bKey, float $kinshipFrac): string
    {
        if ($aKey === $bKey) {
            return 'Mismo animal';
        }

        $nodeA = $this->graph->get($aKey);
        $nodeB = $this->graph->get($bKey);
        if ($nodeA === null || $nodeB === null) {
            return 'Sin parentesco conocido';
        }

        [$aSire, $aDam] = $this->graph->parentsOf($aKey);
        [$bSire, $bDam] = $this->graph->parentsOf($bKey);

        if ($bSire === $aKey || $bDam === $aKey) {
            return $this->parentChildLabel($nodeA->sex, $nodeB->sex);
        }
        if ($aSire === $bKey || $aDam === $bKey) {
            return $this->parentChildLabel($nodeB->sex, $nodeA->sex);
        }

        // Grandparent-grandchild
        if ($this->isGrandparent($aKey, $bKey)) {
            return $this->grandparentChildLabel($nodeA->sex, $nodeB->sex);
        }
        if ($this->isGrandparent($bKey, $aKey)) {
            return $this->grandparentChildLabel($nodeB->sex, $nodeA->sex);
        }

        // Siblings (same generation parents)
        $sharedSire = $aSire !== null && $aSire === $bSire;
        $sharedDam = $aDam !== null && $aDam === $bDam;
        if ($sharedSire && $sharedDam) {
            return 'Hermanos completos';
        }
        if ($sharedSire || $sharedDam) {
            return 'Medios hermanos';
        }

        // Uncle/aunt - nephew/niece
        if ($this->isSiblingOfParent($aKey, $bKey) || $this->isSiblingOfParent($bKey, $aKey)) {
            return 'Tío/a y sobrino/a';
        }

        // First cousins
        if ($this->areFirstCousins($aKey, $bKey)) {
            return 'Primos hermanos';
        }

        return $kinshipFrac > 0.0 ? 'Parentesco lejano' : 'Sin parentesco conocido';
    }

    /**
     * Collects all simple ancestral paths starting at `$startKey` up to `MAX_DEPTH`.
     *
     * @return array<string, list<list<string>>> ancestorKey => list of paths [startKey, ..., ancestorKey]
     */
    private function collectSimplePaths(string $startKey): array
    {
        $pathsByAncestor = [];

        $dfs = function (string $current, array $path, array $visited) use (&$dfs, &$pathsByAncestor): void {
            $pathsByAncestor[$current][] = $path;

            if (count($path) - 1 >= self::MAX_DEPTH) {
                return;
            }

            foreach ($this->graph->parentsOf($current) as $parentKey) {
                if ($parentKey === null || isset($visited[$parentKey])) {
                    continue;
                }
                $nextPath = $path;
                $nextPath[] = $parentKey;
                $dfs($parentKey, $nextPath, $visited + [$parentKey => true]);
            }
        };

        $dfs($startKey, [$startKey], [$startKey => true]);

        return $pathsByAncestor;
    }

    private function parentChildLabel(?string $parentSex, ?string $childSex): string
    {
        if ($parentSex === 'M') {
            return $childSex === 'H' ? 'Padre e hija' : 'Padre e hijo';
        }

        return $childSex === 'H' ? 'Madre e hija' : 'Madre e hijo';
    }

    private function grandparentChildLabel(?string $gpSex, ?string $gcSex): string
    {
        if ($gpSex === 'M') {
            return $gcSex === 'H' ? 'Abuelo y nieta' : 'Abuelo y nieto';
        }

        return $gcSex === 'H' ? 'Abuela y nieta' : 'Abuela y nieto';
    }

    private function isGrandparent(string $gpKey, string $gcKey): bool
    {
        foreach ($this->graph->parentsOf($gcKey) as $parentKey) {
            if ($parentKey === null) {
                continue;
            }
            if (in_array($gpKey, $this->graph->parentsOf($parentKey), true)) {
                return true;
            }
        }

        return false;
    }

    private function isSiblingOfParent(string $aKey, string $bKey): bool
    {
        [$aSire, $aDam] = $this->graph->parentsOf($aKey);
        if ($aSire === null && $aDam === null) {
            return false;
        }

        foreach ($this->graph->parentsOf($bKey) as $bParent) {
            if ($bParent === null || $bParent === $aKey) {
                continue;
            }
            [$bpSire, $bpDam] = $this->graph->parentsOf($bParent);
            if (($aSire !== null && $aSire === $bpSire) || ($aDam !== null && $aDam === $bpDam)) {
                return true;
            }
        }

        return false;
    }

    private function areFirstCousins(string $aKey, string $bKey): bool
    {
        foreach ($this->graph->parentsOf($aKey) as $pa) {
            if ($pa === null) {
                continue;
            }
            [$paS, $paD] = $this->graph->parentsOf($pa);
            foreach ($this->graph->parentsOf($bKey) as $pb) {
                if ($pb === null || $pa === $pb) {
                    continue;
                }
                [$pbS, $pbD] = $this->graph->parentsOf($pb);
                if (($paS !== null && $paS === $pbS) || ($paD !== null && $paD === $pbD)) {
                    return true;
                }
            }
        }

        return false;
    }
}

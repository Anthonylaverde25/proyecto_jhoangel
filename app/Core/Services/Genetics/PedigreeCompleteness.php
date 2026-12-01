<?php

declare(strict_types=1);

namespace App\Core\Services\Genetics;

use App\Core\ValueObjects\Genetics\PedigreeGraph;

/**
 * Evaluates pedigree completeness per generation (G1..Gn) and the 5-generation PEC index.
 */
final class PedigreeCompleteness
{
    /**
     * @return array{
     *     by_generation: list<float>,
     *     known_by_generation: list<int>,
     *     possible_by_generation: list<int>,
     *     max_depth_known: int,
     *     index_5g: float
     * }
     */
    public function analyze(string $nodeKey, PedigreeGraph $graph, int $requestedGenerations = 3): array
    {
        $requestedGenerations = max(1, min(6, $requestedGenerations));
        $maxEval = 6;
        $knownCounts = array_fill(1, $maxEval, 0);

        $walk = function (string $currentKey, int $gen, array $visited) use (&$walk, &$knownCounts, $graph, $maxEval): void {
            if ($gen > $maxEval) {
                return;
            }

            foreach ($graph->parentsOf($currentKey) as $parentKey) {
                if ($parentKey === null || isset($visited[$parentKey])) {
                    continue;
                }
                $knownCounts[$gen]++;
                $walk($parentKey, $gen + 1, $visited + [$parentKey => true]);
            }
        };

        if ($graph->has($nodeKey)) {
            $walk($nodeKey, 1, [$nodeKey => true]);
        }

        $maxDepthKnown = 0;
        for ($g = 1; $g <= $maxEval; $g++) {
            if ($knownCounts[$g] > 0) {
                $maxDepthKnown = $g;
            }
        }

        // 5-generation completeness index (unweighted mean over generations 1..5).
        $sum5g = 0.0;
        for ($g = 1; $g <= 5; $g++) {
            $possible = 1 << $g;
            $sum5g += ($knownCounts[$g] / $possible) * 100.0;
        }
        $index5g = round($sum5g / 5.0, 1);

        $displayDepth = max($requestedGenerations, $maxDepthKnown);
        $displayDepth = max(1, min($maxEval, $displayDepth));

        $byGen = [];
        $knownByGen = [];
        $possibleByGen = [];
        for ($g = 1; $g <= $displayDepth; $g++) {
            $possible = 1 << $g;
            $known = min($possible, $knownCounts[$g]);
            $knownByGen[] = $known;
            $possibleByGen[] = $possible;
            $byGen[] = round(($known / $possible) * 100.0, 1);
        }

        return [
            'by_generation' => $byGen,
            'known_by_generation' => $knownByGen,
            'possible_by_generation' => $possibleByGen,
            'max_depth_known' => $maxDepthKnown,
            'index_5g' => $index5g,
        ];
    }
}

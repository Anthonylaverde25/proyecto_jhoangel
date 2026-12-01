<?php

declare(strict_types=1);

namespace App\Core\ValueObjects\Genetics;

/**
 * Immutable directed acyclic graph (DAG) of a single company's pedigree.
 * Computes topological ranks (`rank(founder) = 0`, `rank(child) = 1 + max(rank(sire), rank(dam))`)
 * so kinship descent never relies on nullable birth dates.
 */
final class PedigreeGraph
{
    public const MAX_DEPTH = 20;

    /** @var array<string, PedigreeNode> */
    private array $nodes;

    /** @var array<string, list<string>> parentKey => list<childKey> */
    private array $childrenMap = [];

    /** @var array<string, int> nodeKey => topological rank */
    private array $ranks = [];

    /**
     * @param array<string, PedigreeNode> $nodes
     */
    public function __construct(array $nodes)
    {
        $this->nodes = $nodes;
        $this->buildIndicesAndRanks();
    }

    public function get(string $nodeKey): ?PedigreeNode
    {
        return $this->nodes[$nodeKey] ?? null;
    }

    public function has(string $nodeKey): bool
    {
        return isset($this->nodes[$nodeKey]);
    }

    /**
     * @return array<string, PedigreeNode>
     */
    public function allNodes(): array
    {
        return $this->nodes;
    }

    /**
     * @return array{0: ?string, 1: ?string} [fatherKey, motherKey]
     */
    public function parentsOf(string $nodeKey): array
    {
        $node = $this->nodes[$nodeKey] ?? null;
        if ($node === null) {
            return [null, null];
        }

        $father = $node->fatherKey !== null && isset($this->nodes[$node->fatherKey]) ? $node->fatherKey : null;
        $mother = $node->motherKey !== null && isset($this->nodes[$node->motherKey]) ? $node->motherKey : null;

        return [$father, $mother];
    }

    /**
     * @return list<string>
     */
    public function childrenOf(string $nodeKey): array
    {
        return $this->childrenMap[$nodeKey] ?? [];
    }

    public function rankOf(string $nodeKey): int
    {
        return $this->ranks[$nodeKey] ?? 0;
    }

    public function isYounger(string $aKey, string $bKey): bool
    {
        return $this->rankOf($aKey) > $this->rankOf($bKey);
    }

    /**
     * Checks whether assigning `$proposedParentKey` as parent of `$childKey` would form a cycle.
     */
    public function wouldCreateCycle(string $childKey, string $proposedParentKey): bool
    {
        if ($childKey === $proposedParentKey) {
            return true;
        }

        if (!isset($this->nodes[$childKey]) || !isset($this->nodes[$proposedParentKey])) {
            return false;
        }

        return $this->isAncestorOf($childKey, $proposedParentKey);
    }

    public function isAncestorOf(string $candidateAncestorKey, string $nodeKey): bool
    {
        $visited = [$nodeKey => true];
        $queue = [[$nodeKey, 0]];

        while ($queue !== []) {
            [$current, $depth] = array_shift($queue);
            if ($depth >= self::MAX_DEPTH) {
                continue;
            }

            foreach ($this->parentsOf($current) as $parentKey) {
                if ($parentKey === null) {
                    continue;
                }
                if ($parentKey === $candidateAncestorKey) {
                    return true;
                }
                if (!isset($visited[$parentKey])) {
                    $visited[$parentKey] = true;
                    $queue[] = [$parentKey, $depth + 1];
                }
            }
        }

        return false;
    }

    /**
     * Builds the flat list of ancestor slots up to `$generations` (1..6) for `/pedigree`.
     *
     * @return list<array<string, mixed>>
     */
    public function ancestors(string $rootKey, int $generations = 3): array
    {
        $root = $this->nodes[$rootKey] ?? null;
        if ($root === null) {
            return [];
        }

        $generations = max(1, min(6, $generations));
        $result = [];

        /** @var list<array{pos: string, parent_pos: ?string, gen: int, line: string, sex: string, key: ?string, path: array<string, true>}> $queue */
        $queue = [
            [
                'pos' => 'S',
                'parent_pos' => null,
                'gen' => 1,
                'line' => 'PATERNAL',
                'sex' => 'M',
                'key' => $this->parentsOf($rootKey)[0],
                'path' => [$rootKey => true],
            ],
            [
                'pos' => 'D',
                'parent_pos' => null,
                'gen' => 1,
                'line' => 'MATERNAL',
                'sex' => 'H',
                'key' => $this->parentsOf($rootKey)[1],
                'path' => [$rootKey => true],
            ],
        ];

        while ($queue !== []) {
            $slot = array_shift($queue);
            $nodeKey = $slot['key'];
            $node = $nodeKey !== null && !isset($slot['path'][$nodeKey])
                ? ($this->nodes[$nodeKey] ?? null)
                : null;

            if ($node === null) {
                $result[] = [
                    'generation' => $slot['gen'],
                    'position' => $slot['pos'],
                    'parent_position' => $slot['parent_pos'],
                    'line' => $slot['line'],
                    'node_type' => 'UNKNOWN',
                    'id' => null,
                    'semen_sire_id' => null,
                    'identification' => null,
                    'label' => null,
                    'is_tagged' => false,
                    'sex' => $slot['sex'],
                    'breed' => null,
                    'category' => null,
                    'birth_date' => null,
                    'status' => null,
                    'in_herd' => false,
                    'batch_id' => null,
                    'batch_name' => null,
                    'registry_code' => null,
                    'stud_name' => null,
                    'is_unknown' => true,
                ];
                continue;
            }

            $result[] = [
                'generation' => $slot['gen'],
                'position' => $slot['pos'],
                'parent_position' => $slot['parent_pos'],
                'line' => $slot['line'],
                'node_type' => $node->nodeType,
                'id' => $node->id,
                'semen_sire_id' => $node->semenSireId,
                'identification' => $node->identification,
                'label' => $node->label,
                'is_tagged' => $node->isTagged,
                'sex' => $node->sex ?? $slot['sex'],
                'breed' => $node->breed,
                'category' => $node->category,
                'birth_date' => $node->birthDate,
                'status' => $node->status->value,
                'in_herd' => $node->inHerd,
                'batch_id' => $node->batchId,
                'batch_name' => $node->batchName,
                'registry_code' => $node->registryCode,
                'stud_name' => $node->studName,
                'is_unknown' => false,
            ];

            if ($slot['gen'] < $generations) {
                [$sireKey, $damKey] = $this->parentsOf($node->nodeKey);
                $nextPath = $slot['path'] + [$node->nodeKey => true];
                $queue[] = [
                    'pos' => $slot['pos'] . 'S',
                    'parent_pos' => $slot['pos'],
                    'gen' => $slot['gen'] + 1,
                    'line' => $slot['line'],
                    'sex' => 'M',
                    'key' => $sireKey,
                    'path' => $nextPath,
                ];
                $queue[] = [
                    'pos' => $slot['pos'] . 'D',
                    'parent_pos' => $slot['pos'],
                    'gen' => $slot['gen'] + 1,
                    'line' => $slot['line'],
                    'sex' => 'H',
                    'key' => $damKey,
                    'path' => $nextPath,
                ];
            }
        }

        return $result;
    }

    /**
     * Collects descendants up to `$generations` (1..6) in pre-order tree_path order.
     *
     * @return array{
     *     rows: list<array{generation: int, tree_path: string, node: PedigreeNode, parent_in_tree: PedigreeNode, mate: ?PedigreeNode}>,
     *     has_more_generations: bool
     * }
     */
    public function descendants(string $rootKey, int $generations = 2): array
    {
        $root = $this->nodes[$rootKey] ?? null;
        if ($root === null) {
            return ['rows' => [], 'has_more_generations' => false];
        }

        $generations = max(1, min(6, $generations));
        $rows = [];
        $hasMore = false;

        $walk = function (
            PedigreeNode $parent,
            int $depth,
            string $prefix,
            array $visitedInBranch,
        ) use (&$walk, &$rows, &$hasMore, $generations): void {
            $children = $this->childrenOf($parent->nodeKey);
            $index = 0;

            foreach ($children as $childKey) {
                if (isset($visitedInBranch[$childKey])) {
                    continue;
                }
                $child = $this->nodes[$childKey] ?? null;
                if ($child === null) {
                    continue;
                }

                $index++;
                $treePath = $prefix === '' ? (string) $index : "{$prefix}.{$index}";
                [$fatherKey, $motherKey] = $this->parentsOf($childKey);
                $mateKey = $fatherKey === $parent->nodeKey ? $motherKey : $fatherKey;
                $mate = $mateKey !== null ? ($this->nodes[$mateKey] ?? null) : null;

                $rows[] = [
                    'generation' => $depth,
                    'tree_path' => $treePath,
                    'node' => $child,
                    'parent_in_tree' => $parent,
                    'mate' => $mate,
                ];

                if ($depth < $generations) {
                    $walk($child, $depth + 1, $treePath, $visitedInBranch + [$childKey => true]);
                } elseif ($this->childrenOf($childKey) !== []) {
                    $hasMore = true;
                }
            }
        };

        $walk($root, 1, '', [$rootKey => true]);

        return [
            'rows' => $rows,
            'has_more_generations' => $hasMore,
        ];
    }

    private function buildIndicesAndRanks(): void
    {
        $inDegree = [];
        foreach ($this->nodes as $key => $node) {
            $inDegree[$key] = 0;
        }

        foreach ($this->nodes as $key => $node) {
            $parents = [];
            if ($node->fatherKey !== null && isset($this->nodes[$node->fatherKey]) && $node->fatherKey !== $key) {
                $parents[$node->fatherKey] = true;
            }
            if ($node->motherKey !== null && isset($this->nodes[$node->motherKey]) && $node->motherKey !== $key) {
                $parents[$node->motherKey] = true;
            }

            foreach (array_keys($parents) as $parentKey) {
                $this->childrenMap[$parentKey][] = $key;
                $inDegree[$key]++;
            }
        }

        // Deterministic child order: newest birth_date first, then id ascending.
        foreach ($this->childrenMap as $parentKey => $childKeys) {
            usort($childKeys, function (string $a, string $b): int {
                $na = $this->nodes[$a];
                $nb = $this->nodes[$b];
                $cmp = strcmp((string) ($nb->birthDate ?? ''), (string) ($na->birthDate ?? ''));
                if ($cmp !== 0) {
                    return $cmp;
                }

                return ($na->id ?? 0) <=> ($nb->id ?? 0);
            });
            $this->childrenMap[$parentKey] = $childKeys;
        }

        // Kahn's topological sort for DAG ranks: rank(founder) = 0, rank(child) = 1 + max(rank(parents)).
        $queue = [];
        foreach ($inDegree as $key => $deg) {
            if ($deg === 0) {
                $this->ranks[$key] = 0;
                $queue[] = $key;
            }
        }

        $head = 0;
        $maxRank = 0;
        while ($head < count($queue)) {
            $u = $queue[$head++];
            $uRank = $this->ranks[$u];
            if ($uRank > $maxRank) {
                $maxRank = $uRank;
            }

            foreach ($this->childrenMap[$u] ?? [] as $v) {
                $candidateRank = $uRank + 1;
                if (!isset($this->ranks[$v]) || $candidateRank > $this->ranks[$v]) {
                    $this->ranks[$v] = $candidateRank;
                }
                $inDegree[$v]--;
                if ($inDegree[$v] === 0) {
                    $queue[] = $v;
                }
            }
        }

        // Fallback for any nodes trapped in a corrupt DB cycle.
        foreach ($this->nodes as $key => $node) {
            if (!isset($this->ranks[$key])) {
                $this->ranks[$key] = ++$maxRank;
            }
        }
    }
}

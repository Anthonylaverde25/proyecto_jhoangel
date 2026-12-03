<?php

declare(strict_types=1);

namespace App\Application\UseCases\Deaths;

use App\Core\Interfaces\IMortalityReader;

/**
 * "¿Cuántas murieron, de qué y en qué lote?": the deaths of a period, one row each, with the live
 * heads of today (in total and in each batch they died from) for a mortality rate.
 */
final class ListDeathsUseCase
{
    public function __construct(private readonly IMortalityReader $reader)
    {
    }

    /**
     * @return array{deaths: list<array<string, mixed>>, live_heads: array{total: int, by_batch: array<int, int>}, from: ?string, to: ?string}
     */
    public function __invoke(int $companyId, ?string $from, ?string $to, ?int $batchId, ?int $causeId): array
    {
        $deaths = $this->reader->deaths($companyId, $from, $to, $batchId, $causeId);
        $batchIds = array_values(array_unique(array_filter(array_map(
            static fn (array $d): ?int => $d['batch_id'],
            $deaths,
        ))));

        return [
            'deaths' => $deaths,
            'live_heads' => $this->reader->liveHeads($companyId, $batchIds),
            'from' => $from,
            'to' => $to,
        ];
    }
}

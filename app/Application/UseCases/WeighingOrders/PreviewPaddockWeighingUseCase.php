<?php

declare(strict_types=1);

namespace App\Application\UseCases\WeighingOrders;

use App\Application\DTOs\RegisterPaddockWeighingDTO;
use App\Application\Services\GroupWeighingRecorder;
use App\Application\Services\GroupWeighingReview;
use App\Application\Services\PaddockWeighingPlanner;
use App\Core\Exceptions\WeighingOrderDomainException;
use App\Core\Interfaces\IPaddockRepository;

/**
 * A paddock weighing checked and written nowhere, for an AI channel to show before the user says yes:
 * each batch and category with its average now and the one it would receive, what keeps its weights,
 * a weight its history makes hard to believe, and batches weighed together that weigh very
 * differently today.
 */
final class PreviewPaddockWeighingUseCase
{
    /** Above this gap between current averages, one shared figure is false for both batches. */
    private const FAR_APART_RATIO = 1.15;

    public function __construct(
        private readonly PaddockWeighingPlanner $planner,
        private readonly GroupWeighingRecorder $recorder,
        private readonly GroupWeighingReview $review,
        private readonly IPaddockRepository $paddocks,
    ) {}

    /**
     * @return array{rows: list<array<string, mixed>>, untouched: list<array<string, mixed>>, warnings: list<string>}
     *
     * @throws WeighingOrderDomainException
     */
    public function __invoke(RegisterPaddockWeighingDTO $dto): array
    {
        $date = $this->recorder->date($dto->weighingDate)->format('Y-m-d');
        $plan = $this->planner->plan($dto);
        $review = $this->review->review(
            $plan['averages'],
            $this->paddocks->categoryWeightsByBatch($dto->paddockId, $dto->companyId),
            $plan['animals'],
            $date,
            nameBatch: true,
        );

        $together = [];
        foreach ($review['rows'] as $row) {
            if ($row['weighed_together']) {
                $together[($row['category_id'] ?? 0).':'.($row['sex'] ?? '')][] = $row;
            }
        }

        return [
            'rows' => $review['rows'],
            'untouched' => $review['untouched'],
            'warnings' => [...array_values(array_filter(array_map(fn (array $group): ?string => $this->farApart($group), $together))), ...$review['warnings']],
        ];
    }

    /** @param list<array<string, mixed>> $group the review rows of one category weighed together */
    private function farApart(array $group): ?string
    {
        $known = array_filter($group, static fn (array $row): bool => ($row['current_average_kg'] ?? 0) > 0);
        if (count($known) < 2) {
            return null;
        }

        $kgs = array_map(static fn (array $row): float => (float) $row['current_average_kg'], $known);
        if (max($kgs) / min($kgs) <= self::FAR_APART_RATIO) {
            return null;
        }

        $each = implode(' y ', array_map(
            static fn (array $row): string => sprintf('%s %s kg', $row['batch_name'], number_format((float) $row['current_average_kg'], 0, ',', '.')),
            $known
        ));

        return "{$group[0]['label']}: {$each} pesan hoy muy distinto; un solo promedio no describe a ninguno.";
    }
}

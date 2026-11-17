<?php

declare(strict_types=1);

namespace App\Application\UseCases\Dehornings;

use App\Core\Interfaces\ICaravanDehorningRepository;

final class ListDehorningCandidatesUseCase
{
    public function __construct(
        private readonly ICaravanDehorningRepository $dehorningRepository
    ) {
    }

    /**
     * @return array{
     *     candidates: list<array{
     *         id: int,
     *         caravan_number: string,
     *         tag_number: ?string,
     *         category_id: ?int,
     *         category_code: ?string,
     *         category_name: ?string,
     *         birth_date: ?string,
     *         is_nursing: ?bool,
     *         castration_status: ?string,
     *         castration_status_label: ?string
     *     }>
     * }
     */
    public function __invoke(int $companyId, int $batchId): array
    {
        return [
            'candidates' => $this->dehorningRepository->candidatesByBatch($companyId, $batchId),
        ];
    }
}

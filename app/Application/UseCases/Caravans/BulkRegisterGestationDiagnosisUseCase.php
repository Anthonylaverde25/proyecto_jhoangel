<?php

declare(strict_types=1);

namespace App\Application\UseCases\Caravans;

use App\Application\DTOs\GestationDiagnosisResult;
use App\Application\DTOs\RegisterGestationDiagnosisDTO;
use Illuminate\Support\Facades\DB;

final class BulkRegisterGestationDiagnosisUseCase
{
    public function __construct(
        private readonly RegisterGestationDiagnosisUseCase $registerGestationDiagnosisUseCase
    ) {
    }

    /**
     * Execute the bulk gestation diagnosis registration.
     *
     * @param RegisterGestationDiagnosisDTO[] $dtos
     * @param int $companyId
     * @return GestationDiagnosisResult[]
     */
    public function __invoke(array $dtos, int $companyId): array
    {
        return DB::transaction(function () use ($dtos, $companyId) {
            $results = [];
            foreach ($dtos as $dto) {
                $results[] = ($this->registerGestationDiagnosisUseCase)($dto, $companyId);
            }
            return $results;
        });
    }
}

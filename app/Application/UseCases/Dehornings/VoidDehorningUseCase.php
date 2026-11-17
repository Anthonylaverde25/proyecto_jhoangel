<?php

declare(strict_types=1);

namespace App\Application\UseCases\Dehornings;

use App\Core\Exceptions\DomainException;
use App\Core\Interfaces\ICaravanDehorningRepository;
use App\Core\Interfaces\ICaravanRepository;
use Illuminate\Support\Facades\DB;

final class VoidDehorningUseCase
{
    public function __construct(
        private readonly ICaravanDehorningRepository $dehorningRepository,
        private readonly ICaravanRepository $caravanRepository
    ) {
    }

    /**
     * @return array{
     *     id: int,
     *     caravan_id: int,
     *     dehorned_on: string,
     *     method: ?string,
     *     notes: ?string,
     *     category_id: ?int,
     *     category_code: ?string,
     *     category_name: ?string,
     *     voided_at: string,
     *     void_reason: ?string
     * }
     */
    public function __invoke(int $companyId, int $dehorningId, ?string $reason, ?int $userId): array
    {
        return DB::transaction(function () use ($companyId, $dehorningId, $reason, $userId): array {
            $dehorning = $this->dehorningRepository->findActive($dehorningId);
            if ($dehorning === null || $dehorning['company_id'] !== $companyId) {
                throw new DomainException('El descorne no existe o ya fue anulado.');
            }

            $caravanId = $dehorning['caravan_id'];
            $caravan = $this->caravanRepository->findById($caravanId);
            if ($caravan === null || $caravan->getCompanyId() !== $companyId) {
                throw new DomainException('La caravana vinculada no existe o no pertenece a la empresa.');
            }

            // Dehorning is independent of category transitions: voiding never reverts or is blocked by later category changes.
            $this->dehorningRepository->void($dehorningId, $reason, $userId);

            return [
                'id' => $dehorningId,
                'caravan_id' => $caravanId,
                'dehorned_on' => $dehorning['dehorned_on'],
                'method' => $dehorning['method']?->value,
                'notes' => $dehorning['notes'],
                'category_id' => $dehorning['category_id'],
                'category_code' => $dehorning['category_code'],
                'category_name' => $dehorning['category_name'],
                'voided_at' => date('Y-m-d H:i:s'),
                'void_reason' => $reason,
            ];
        });
    }
}

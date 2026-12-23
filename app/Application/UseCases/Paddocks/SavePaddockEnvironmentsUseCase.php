<?php

declare(strict_types=1);

namespace App\Application\UseCases\Paddocks;

use App\Core\Enums\PaddockEnvironment;
use App\Core\Enums\PaddockKind;
use App\Core\Exceptions\PaddockException;
use App\Core\Interfaces\IPaddockEnvironmentRepository;
use App\Core\Interfaces\IPaddockRepository;
use App\Core\ValueObjects\PaddockEnvironmentArea;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/**
 * Declares the kinds of land of a paddock. The list replaces the one it had; an empty one leaves the
 * paddock undescribed.
 */
final class SavePaddockEnvironmentsUseCase
{
    public function __construct(
        private readonly IPaddockRepository $paddocks,
        private readonly IPaddockEnvironmentRepository $environments,
    ) {
    }

    /**
     * @param list<array{environment: PaddockEnvironment, area_ha: ?string}> $rows
     * @return list<PaddockEnvironmentArea>
     */
    public function __invoke(int $paddockId, int $companyId, array $rows, ?int $userId): array
    {
        $declared = PaddockEnvironmentArea::declareAll($rows);

        return DB::transaction(function () use ($paddockId, $companyId, $declared, $userId): array {
            $paddock = $this->paddocks->findForUpdate($paddockId, $companyId) ?? throw new ModelNotFoundException('El potrero no existe.');
            if ($paddock->kind !== PaddockKind::PASTURE) {
                throw PaddockException::on('environments', "{$paddock->name} es un corral: el ambiente se carga en los potreros.");
            }
            if (!$paddock->isActive) {
                throw PaddockException::on('environments', "{$paddock->name} está archivado: reactivalo para cargar su ambiente.");
            }
            $this->environments->replace($paddockId, $companyId, $declared, $userId);

            return $declared;
        });
    }
}

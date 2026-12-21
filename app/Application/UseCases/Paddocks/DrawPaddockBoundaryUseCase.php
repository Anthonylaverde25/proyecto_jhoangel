<?php

declare(strict_types=1);

namespace App\Application\UseCases\Paddocks;

use App\Application\DTOs\PaddockBoundaryDrawing;
use App\Core\Entities\PaddockBoundaryEntity;
use App\Core\Enums\PaddockBoundarySource;
use App\Core\Exceptions\PaddockException;
use App\Core\Interfaces\IPaddockBoundaryRepository;
use App\Core\Interfaces\IPaddockRepository;
use App\Core\Services\PaddockBoundaryWarnings;
use App\Core\ValueObjects\GeoPolygon;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/**
 * Draws or redraws a paddock's outline (MP1): the current version is closed and a new one holds the
 * polygon and its measures. Saving the same outline again changes nothing (DI6). The warnings are
 * returned, never enforced: the declared hectares stay as they are until the producer adopts the
 * measured ones.
 */
final class DrawPaddockBoundaryUseCase
{
    public function __construct(
        private readonly IPaddockRepository $paddocks,
        private readonly IPaddockBoundaryRepository $boundaries,
        private readonly PaddockBoundaryWarnings $warnings,
    ) {
    }

    /** @param mixed $geometry decoded GeoJSON Polygon */
    public function __invoke(int $paddockId, int $companyId, mixed $geometry, ?int $userId, PaddockBoundarySource $source = PaddockBoundarySource::DRAWN): PaddockBoundaryDrawing
    {
        $polygon = GeoPolygon::fromGeoJson($geometry);

        return DB::transaction(function () use ($paddockId, $companyId, $polygon, $userId, $source): PaddockBoundaryDrawing {
            $paddock = $this->paddocks->findForUpdate($paddockId, $companyId) ?? throw new ModelNotFoundException('El potrero no existe.');
            if (!$paddock->isActive) {
                throw PaddockException::on('geometry', 'El potrero está archivado: reactivalo para cambiar su contorno.');
            }

            $current = $this->boundaries->currentOf($paddockId, $companyId);
            $saved = $current;
            if ($current === null || !$current->polygon->equals($polygon)) {
                if ($current !== null) {
                    $this->boundaries->supersede($current->superseded(new \DateTimeImmutable()));
                }
                $saved = $this->boundaries->create(PaddockBoundaryEntity::draw($companyId, $paddockId, $polygon, $source, $userId));
            }

            $view = $this->boundaries->currentView($paddockId, $companyId)
                ?? throw new \LogicException('The outline just saved is not current.');

            return new PaddockBoundaryDrawing(
                $view,
                $this->warnings->for($saved->measures, $paddock->areaHa, $this->boundaries->otherCentroids($companyId, $paddockId)),
            );
        });
    }
}

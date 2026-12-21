<?php

declare(strict_types=1);

namespace App\Application\UseCases\Paddocks;

use App\Application\DTOs\PaddockBoundaryMap;
use App\Core\Interfaces\IPaddockBoundaryRepository;

/** The current outlines of the company, archived paddocks included (MP9), and the box framing them. */
final class ListPaddockBoundariesUseCase
{
    public function __construct(private readonly IPaddockBoundaryRepository $boundaries)
    {
    }

    public function __invoke(int $companyId): PaddockBoundaryMap
    {
        $views = $this->boundaries->currentViews($companyId);
        if ($views === []) {
            return new PaddockBoundaryMap([], null);
        }

        $boxes = array_map(static fn ($view) => $view->boundary->measures->bbox(), $views);

        return new PaddockBoundaryMap($views, [
            min(array_column($boxes, 0)),
            min(array_column($boxes, 1)),
            max(array_column($boxes, 2)),
            max(array_column($boxes, 3)),
        ]);
    }
}

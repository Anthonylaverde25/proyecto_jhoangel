<?php

declare(strict_types=1);

namespace App\Application\UseCases\Paddocks;

final class PaddockBoundaryUseCases
{
    public function __construct(
        public readonly ListPaddockBoundariesUseCase $list,
        public readonly DrawPaddockBoundaryUseCase $draw,
        public readonly RemovePaddockBoundaryUseCase $remove,
    ) {
    }
}

<?php

declare(strict_types=1);

namespace App\Application\Aggregators;

use App\Application\UseCases\Genetics\GetDescendantsUseCase;
use App\Application\UseCases\Genetics\GetKinshipUseCase;
use App\Application\UseCases\Genetics\GetPedigreeUseCase;
use App\Application\UseCases\Genetics\ListInbreedingUseCase;
use App\Application\UseCases\Genetics\SimulateMatingsUseCase;

/**
 * Domain Aggregator for Genetics & Genealogy use cases.
 */
final readonly class GeneticsUseCases
{
    public function __construct(
        public GetPedigreeUseCase $pedigree,
        public GetDescendantsUseCase $descendants,
        public GetKinshipUseCase $kinship,
        public ListInbreedingUseCase $inbreeding,
        public SimulateMatingsUseCase $matingSimulation,
    ) {
    }
}

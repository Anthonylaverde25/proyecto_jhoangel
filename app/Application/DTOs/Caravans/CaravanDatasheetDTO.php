<?php

declare(strict_types=1);

namespace App\Application\DTOs\Caravans;

/**
 * Immutable read-model DTO representing the consolidated technical datasheet of a single animal.
 */
final readonly class CaravanDatasheetDTO
{
    /**
     * @param  array{id: int, name: string, cuit: ?string, renspa: ?string}  $company
     * @param  array{can_view_weights: bool, can_view_health: bool, can_view_breeding: bool}  $permissions
     * @param  array<string, mixed>  $animal
     * @param  array<string, mixed>  $weights
     * @param  array<string, mixed>  $reproduction
     * @param  array<string, mixed>  $health
     * @param  array<string, mixed>  $lineage
     * @param  array<string, mixed>  $traceability
     */
    public function __construct(
        public string $generatedAt,
        public array $company,
        public array $permissions,
        public array $animal,
        public array $weights,
        public array $reproduction,
        public array $health,
        public array $lineage,
        public array $traceability,
    ) {}
}

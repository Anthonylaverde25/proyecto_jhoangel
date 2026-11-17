<?php

declare(strict_types=1);

namespace App\Core\Interfaces;

/**
 * Read model port for gathering all company-scoped historical and clinical sections
 * required to assemble a complete animal technical datasheet.
 */
interface ICaravanDatasheetReader
{
    /**
     * Reads the supplementary sections for a verified caravan belonging to $companyId.
     *
     * @return array{
     *     weights: list<array<string, mixed>>,
     *     gestations_history: list<array<string, mixed>>,
     *     bull_evaluations: list<array<string, mixed>>,
     *     body_conditions: list<array<string, mixed>>,
     *     diagnoses: list<array<string, mixed>>,
     *     mother: array{id: int, identification: ?string, breed: ?string}|null,
     *     father: array{id: int, identification: ?string, breed: ?string}|null,
     *     offspring: list<array{id: int, identification: ?string, sex: ?string, birth_date: ?string, category: ?string}>,
     *     movements: list<array<string, mixed>>,
     *     category_changes: list<array<string, mixed>>
     * }
     */
    public function readSections(
        int $caravanId,
        int $companyId,
        ?int $motherId,
        ?int $fatherId,
        bool $canViewWeights,
        bool $canViewHealth,
        bool $canViewBreeding
    ): array;
}

<?php

declare(strict_types=1);

namespace App\Core\ValueObjects\Genetics;

use App\Core\Enums\InbreedingRisk;

/**
 * Immutable result of an inbreeding or projected mating calculation.
 */
final readonly class InbreedingResult
{
    /**
     * @param list<array{
     *     node_type: string,
     *     id: ?int,
     *     semen_sire_id: ?int,
     *     identification: ?string,
     *     label: string,
     *     paternal_generations: list<int>,
     *     maternal_generations: list<int>,
     *     contribution: float
     * }> $commonAncestors
     */
    public function __construct(
        public ?float $f,
        public InbreedingRisk $risk,
        public string $riskLabel,
        public string $fieldAction,
        public bool $isLowerBound,
        public array $commonAncestors = [],
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'f' => $this->f,
            'risk' => $this->risk->value,
            'risk_label' => $this->riskLabel,
            'field_action' => $this->fieldAction,
            'is_lower_bound' => $this->isLowerBound,
            'common_ancestors' => $this->commonAncestors,
        ];
    }
}

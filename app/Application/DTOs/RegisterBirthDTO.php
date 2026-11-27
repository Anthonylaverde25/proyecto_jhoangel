<?php

declare(strict_types=1);

namespace App\Application\DTOs;

final readonly class RegisterBirthDTO
{
    public function __construct(
        /** Null when the calf is tagged days after the calving. */
        public ?string $calfIdentification,
        public string $calfSex,
        public ?string $calfCategory,
        public int $calfTeeth = 0,
        public ?float $calfWeight = null,
        public ?int $calfBreedId = null,
        public string $birthDate,
        public int $batchId,
        public int $motherId,
        public ?int $fatherId = null,
        public ?int $gestationId = null,
        /** The coat (pelaje): a colour of the catalog. */
        public ?int $calfColorId = null,
        public ?int $semenSireId = null
    ) {
    }

    /**
     * @param array<string, mixed> $data
     * @return self
     */
    public static function fromArray(array $data): self
    {
        return new self(
            trim((string) ($data['calf_identification'] ?? '')) !== '' ? trim((string) $data['calf_identification']) : null,
            (string) ($data['calf_sex'] ?? ''),
            isset($data['calf_category']) ? (string) $data['calf_category'] : null,
            (int) ($data['calf_teeth'] ?? 0),
            isset($data['calf_weight']) ? (float) $data['calf_weight'] : null,
            isset($data['calf_breed_id']) ? (int) $data['calf_breed_id'] : null,
            (string) ($data['birth_date'] ?? date('Y-m-d')),
            (int) ($data['batch_id'] ?? 0),
            (int) ($data['mother_id'] ?? 0),
            isset($data['father_id']) ? (int) $data['father_id'] : null,
            isset($data['gestation_id']) ? (int) $data['gestation_id'] : null,
            isset($data['calf_color_id']) ? (int) $data['calf_color_id'] : null,
            isset($data['semen_sire_id']) ? (int) $data['semen_sire_id'] : null
        );
    }
}

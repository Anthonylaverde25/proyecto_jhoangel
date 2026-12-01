<?php

declare(strict_types=1);

namespace App\Core\ValueObjects\Genetics;

use App\Core\Enums\VitalStatus;

/**
 * Immutable node in the company pedigree graph.
 * Supports polymorphic keys: `caravan:{id}` for physical animals and `sire:{id}` for external semen sires.
 */
final readonly class PedigreeNode
{
    public const TYPE_CARAVAN = 'CARAVAN';
    public const TYPE_SEMEN_SIRE = 'SEMEN_SIRE';

    public function __construct(
        public string $nodeKey,
        public string $nodeType,
        public ?int $id,
        public ?int $semenSireId,
        public ?string $identification,
        public string $label,
        public bool $isTagged,
        public ?string $sex,
        public ?string $birthDate,
        public ?string $breed,
        public ?string $category,
        public ?int $categoryId,
        public ?string $categoryCode,
        public ?string $subcategory,
        public ?string $fatherKey,
        public ?string $motherKey,
        public ?int $gestationId,
        public ?int $serviceOrderId,
        public ?string $serviceOrderCode,
        public ?string $sireIdentificationMethod,
        public bool $isNursing,
        public ?int $batchId,
        public ?string $batchName,
        public ?string $farmName,
        public VitalStatus $status,
        public bool $inHerd,
        public ?string $deathDate,
        public ?string $exitDate,
        public ?string $exitOrderCode,
        public ?string $registryCode,
        public ?string $studName,
        public bool $hasCrossCompanyParent,
    ) {
    }
}

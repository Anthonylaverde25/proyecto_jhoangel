<?php

declare(strict_types=1);

namespace App\Core\Entities;

use App\Core\Enums\ForageFamily;
use App\Core\Enums\ForageLifeCycle;
use App\Core\Exceptions\ForageException;

/**
 * A plant the company grazes or sows. Never deleted, only switched off, so the paddocks that had it
 * keep their history. `code` identifies the ones of the base list; the company's own have none.
 */
final readonly class ForageEntity
{
    public const MAX_NAME = 80;

    public const MAX_SCIENTIFIC_NAME = 120;

    public function __construct(
        public ?int $id,
        public int $companyId,
        public ?string $code,
        public string $name,
        public ?string $scientificName,
        public ForageFamily $family,
        public ForageLifeCycle $lifeCycle,
        public bool $isActive,
    ) {
    }

    public static function draft(int $companyId, string $name, ?string $scientificName, ForageFamily $family, ForageLifeCycle $lifeCycle): self
    {
        return new self(null, $companyId, null, self::cleanName($name), self::cleanScientificName($scientificName), $family, $lifeCycle, true);
    }

    public function edited(string $name, ?string $scientificName, ForageFamily $family, ForageLifeCycle $lifeCycle): self
    {
        return new self($this->id, $this->companyId, $this->code, self::cleanName($name), self::cleanScientificName($scientificName), $family, $lifeCycle, $this->isActive);
    }

    public function withActive(bool $active): self
    {
        return new self($this->id, $this->companyId, $this->code, $this->name, $this->scientificName, $this->family, $this->lifeCycle, $active);
    }

    private static function cleanName(string $name): string
    {
        $clean = self::squish($name);
        if ($clean === '' || mb_strlen($clean) > self::MAX_NAME) {
            throw ForageException::on('name', 'Indicá un nombre de hasta '.self::MAX_NAME.' caracteres.');
        }

        return $clean;
    }

    private static function cleanScientificName(?string $name): ?string
    {
        $clean = self::squish((string) $name);
        if (mb_strlen($clean) > self::MAX_SCIENTIFIC_NAME) {
            throw ForageException::on('scientific_name', 'El nombre científico tiene hasta '.self::MAX_SCIENTIFIC_NAME.' caracteres.');
        }

        return $clean === '' ? null : $clean;
    }

    private static function squish(string $value): string
    {
        return trim(preg_replace('/\s+/u', ' ', $value) ?? '');
    }
}

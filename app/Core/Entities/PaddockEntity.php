<?php

declare(strict_types=1);

namespace App\Core\Entities;

use App\Core\Enums\PaddockKind;
use App\Core\Exceptions\PaddockException;

/**
 * A physical place of a company where batches stay (P1, P10): a pasture paddock or a pen. Never
 * deleted, only archived, so its history stays.
 */
final readonly class PaddockEntity
{
    public function __construct(
        public ?int $id,
        public int $companyId,
        public string $name,
        public ?string $code,
        public ?string $areaHa,
        public PaddockKind $kind,
        public bool $isActive,
        public ?string $notes,
        /**
         * Hectares of the current drawn outline ("104.3120"), null without one. Read-only: it comes
         * from paddock_boundaries and is never written with the paddock. The declared area_ha is the
         * one every indicator uses (MP4).
         */
        public ?string $measuredAreaHa = null,
    ) {
    }

    public static function draft(int $companyId, string $name, ?string $code, ?string $areaHa, PaddockKind $kind, ?string $notes): self
    {
        return new self(null, $companyId, self::cleanName($name), self::cleanCode($code), self::cleanArea($areaHa), $kind, true, self::cleanNotes($notes));
    }

    public function edited(string $name, ?string $code, ?string $areaHa, PaddockKind $kind, ?string $notes): self
    {
        return new self($this->id, $this->companyId, self::cleanName($name), self::cleanCode($code), self::cleanArea($areaHa), $kind, $this->isActive, self::cleanNotes($notes), $this->measuredAreaHa);
    }

    public function withActive(bool $active): self
    {
        return new self($this->id, $this->companyId, $this->name, $this->code, $this->areaHa, $this->kind, $active, $this->notes, $this->measuredAreaHa);
    }

    public static function cleanName(string $name): string
    {
        $clean = trim(preg_replace('/\s+/', ' ', $name) ?? '');
        if ($clean === '' || mb_strlen($clean) > 100) {
            throw PaddockException::on('name', 'Indicá un nombre de hasta 100 caracteres.');
        }

        return $clean;
    }

    public static function cleanCode(?string $code): ?string
    {
        $clean = mb_strtoupper(trim((string) $code));
        if ($clean === '') {
            return null;
        }
        if (mb_strlen($clean) > 32) {
            throw PaddockException::on('code', 'El código tiene hasta 32 caracteres.');
        }

        return $clean;
    }

    /** Hectares as a decimal string; null means the paddock has no recorded surface. */
    public static function cleanArea(?string $areaHa): ?string
    {
        $raw = trim((string) $areaHa);
        if ($raw === '') {
            return null;
        }
        $raw = str_replace(',', '.', $raw);
        if (!is_numeric($raw) || (float) $raw <= 0 || (float) $raw >= 100000000) {
            throw PaddockException::on('area_ha', 'Las hectáreas tienen que ser un número mayor que cero.');
        }

        return number_format((float) $raw, 2, '.', '');
    }

    private static function cleanNotes(?string $notes): ?string
    {
        $clean = trim((string) $notes);

        return $clean === '' ? null : $clean;
    }
}

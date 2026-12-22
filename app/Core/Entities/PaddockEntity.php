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
    /** Rest expected of a paddock whose producer declared none: a starting point, not agronomic advice. */
    public const DEFAULT_REST_TARGET_DAYS = 60;

    public const MAX_REST_TARGET_DAYS = 365;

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
        /** Days the producer wants it to rest; null = not declared. A pen never has one. */
        public ?int $restTargetDays = null,
    ) {
    }

    public static function draft(int $companyId, string $name, ?string $code, ?string $areaHa, PaddockKind $kind, ?string $notes, ?int $restTargetDays = null): self
    {
        return new self(null, $companyId, self::cleanName($name), self::cleanCode($code), self::cleanArea($areaHa), $kind, true, self::cleanNotes($notes), null, self::cleanRestTarget($restTargetDays, $kind));
    }

    public function edited(string $name, ?string $code, ?string $areaHa, PaddockKind $kind, ?string $notes, ?int $restTargetDays = null): self
    {
        return new self($this->id, $this->companyId, self::cleanName($name), self::cleanCode($code), self::cleanArea($areaHa), $kind, $this->isActive, self::cleanNotes($notes), $this->measuredAreaHa, self::cleanRestTarget($restTargetDays, $kind));
    }

    public function withActive(bool $active): self
    {
        return new self($this->id, $this->companyId, $this->name, $this->code, $this->areaHa, $this->kind, $active, $this->notes, $this->measuredAreaHa, $this->restTargetDays);
    }

    /** The rest its days are compared with: the declared one or the default; null for a pen, which does not rest. */
    public function effectiveRestTargetDays(): ?int
    {
        return $this->kind === PaddockKind::PASTURE ? $this->restTargetDays ?? self::DEFAULT_REST_TARGET_DAYS : null;
    }

    public static function cleanRestTarget(?int $days, PaddockKind $kind): ?int
    {
        if ($days === null || $kind !== PaddockKind::PASTURE) {
            return null;
        }
        if ($days < 1 || $days > self::MAX_REST_TARGET_DAYS) {
            throw PaddockException::on('rest_target_days', 'El descanso objetivo va de 1 a '.self::MAX_REST_TARGET_DAYS.' días.');
        }

        return $days;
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

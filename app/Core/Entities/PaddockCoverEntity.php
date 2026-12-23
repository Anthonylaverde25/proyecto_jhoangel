<?php

declare(strict_types=1);

namespace App\Core\Entities;

use App\Core\Enums\ForageLifeCycle;
use App\Core\Enums\PaddockLandUse;
use App\Core\Exceptions\PaddockException;
use App\Core\ValueObjects\CoverForage;

/**
 * What a paddock was used for between two dates and the forages it had. Without an end it is what the
 * paddock has today. Without a start, the producer does not know since when. Dates are Y-m-d.
 */
final readonly class PaddockCoverEntity
{
    /** @param list<CoverForage> $forages */
    public function __construct(
        public ?int $id,
        public int $companyId,
        public int $paddockId,
        public PaddockLandUse $landUse,
        public ?string $startedOn,
        public ?string $endedOn,
        public ?string $notes,
        public ?int $recordedByUserId,
        public array $forages,
    ) {
    }

    /**
     * A cover as declared, checked on its own; where it fits among the others is PaddockCoverTimeline's.
     *
     * @param list<CoverForage> $forages
     */
    public static function declare(int $companyId, int $paddockId, PaddockLandUse $landUse, ?string $startedOn, ?string $endedOn, ?string $notes, ?int $userId, array $forages, string $today): self
    {
        $errors = [];
        if ($startedOn !== null && $startedOn > $today) {
            $errors['started_on'] = ['La fecha de inicio no puede ser futura.'];
        }
        if ($endedOn !== null && $endedOn > $today) {
            $errors['ended_on'] = ['La fecha de fin no puede ser futura.'];
        } elseif ($startedOn !== null && $endedOn !== null && $endedOn <= $startedOn) {
            $errors['ended_on'] = ['La fecha de fin tiene que ser posterior a la de inicio.'];
        }
        if ($landUse === PaddockLandUse::FORAGE && $forages === []) {
            $errors['forages'] = ['Elegí al menos un forraje.'];
        }
        $seen = [];
        foreach ($forages as $index => $forage) {
            if (isset($seen[$forage->forageId])) {
                $errors['forages'] = ['Hay un forraje repetido.'];
            }
            $seen[$forage->forageId] = true;
            if ($forage->sownOn !== null && $forage->sownOn > ($endedOn ?? $today)) {
                $errors["forages.{$index}.sown_on"] = [$endedOn !== null ? 'La siembra no puede ser posterior al fin del uso.' : 'La fecha de siembra no puede ser futura.'];
            }
        }
        if ($errors !== []) {
            throw PaddockException::many($errors);
        }

        $clean = trim((string) $notes);

        return new self(null, $companyId, $paddockId, $landUse, $startedOn, $endedOn, $clean === '' ? null : $clean, $userId, $forages);
    }

    public function isOpen(): bool
    {
        return $this->endedOn === null;
    }

    /** Whether the paddock had this use on a day; the day a use ends already belongs to the next one. */
    public function standsOn(string $date): bool
    {
        return ($this->startedOn === null || $this->startedOn <= $date) && ($this->endedOn === null || $date < $this->endedOn);
    }

    /** One perennial is enough to call the cover perennial; null when it has no plants. */
    public function lifeCycle(): ?ForageLifeCycle
    {
        if ($this->forages === []) {
            return null;
        }
        foreach ($this->forages as $forage) {
            if ($forage->lifeCycle === ForageLifeCycle::PERENNIAL) {
                return ForageLifeCycle::PERENNIAL;
            }
        }

        return ForageLifeCycle::ANNUAL;
    }
}

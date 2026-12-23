<?php

declare(strict_types=1);

namespace App\Core\Services;

use App\Core\Entities\PaddockCoverEntity;
use App\Core\Exceptions\PaddockException;

/**
 * Where a new cover fits among the ones the paddock already had. They never overlap; one may start
 * the day another ends. Only the oldest one may have an unknown start.
 */
final class PaddockCoverTimeline
{
    /**
     * Checks the new cover and tells which current one it closes, on the day the new one starts.
     *
     * @param list<PaddockCoverEntity> $existing
     */
    public function place(PaddockCoverEntity $new, array $existing): ?PaddockCoverEntity
    {
        $current = null;
        foreach ($existing as $cover) {
            if ($cover->isOpen()) {
                $current = $cover;
            }
        }

        if ($new->startedOn === null && $existing !== [] && !$this->isBeforeAll($new, $existing)) {
            // The end falls inside another cover: no start would fix it.
            foreach ($existing as $cover) {
                if ($this->endsInside($new, $cover)) {
                    throw PaddockException::on('ended_on', $this->overlapMessage($cover));
                }
            }

            throw PaddockException::on('started_on', 'Indicá desde cuándo: el potrero ya tiene otro uso cargado.');
        }

        $closes = $new->isOpen() ? $current : null;
        foreach ($existing as $cover) {
            if ($cover === $closes) {
                if ($cover->startedOn !== null && $new->startedOn <= $cover->startedOn) {
                    throw PaddockException::on('started_on', "El uso actual ({$cover->landUse->label()}) empezó el ".self::date($cover->startedOn).': el nuevo tiene que empezar después. Si ya terminó, cargalo como uso anterior.');
                }

                continue;
            }
            if ($this->overlap($new, $cover)) {
                $runsInto = $new->startedOn !== null && $cover->startedOn !== null && $new->startedOn < $cover->startedOn && $new->endedOn !== null;

                throw PaddockException::on($runsInto ? 'ended_on' : 'started_on', $this->overlapMessage($cover));
            }
        }

        return $closes;
    }

    /** @param list<PaddockCoverEntity> $existing */
    private function isBeforeAll(PaddockCoverEntity $new, array $existing): bool
    {
        if ($new->endedOn === null) {
            return false;
        }
        foreach ($existing as $cover) {
            if ($cover->startedOn === null || $cover->startedOn < $new->endedOn) {
                return false;
            }
        }

        return true;
    }

    private function endsInside(PaddockCoverEntity $new, PaddockCoverEntity $cover): bool
    {
        return $new->endedOn !== null
            && ($cover->startedOn === null || $cover->startedOn < $new->endedOn)
            && ($cover->endedOn === null || $new->endedOn <= $cover->endedOn);
    }

    private function overlap(PaddockCoverEntity $a, PaddockCoverEntity $b): bool
    {
        $startsBeforeEnd = static fn (PaddockCoverEntity $x, PaddockCoverEntity $y): bool => $x->startedOn === null || $y->endedOn === null || $x->startedOn < $y->endedOn;

        return $startsBeforeEnd($a, $b) && $startsBeforeEnd($b, $a);
    }

    private function overlapMessage(PaddockCoverEntity $cover): string
    {
        $label = $cover->landUse->label();
        if ($cover->startedOn === null) {
            return $cover->isOpen()
                ? "El uso actual ({$label}) no tiene fecha de inicio, así que no se sabe si es posterior. Borralo del historial y cargalo de nuevo con su fecha."
                : "Se superpone con {$label}, que está cargado hasta el ".self::date($cover->endedOn).' sin fecha de inicio.';
        }

        return "Se superpone con {$label}, cargado desde el ".self::date($cover->startedOn).($cover->endedOn !== null ? ' hasta el '.self::date($cover->endedOn) : '').'.';
    }

    private static function date(?string $date): string
    {
        return $date === null ? '' : implode('/', array_reverse(explode('-', $date)));
    }
}

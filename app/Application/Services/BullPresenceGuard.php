<?php

declare(strict_types=1);

namespace App\Application\Services;

use App\Core\Exceptions\ServiceOrderDomainException;
use App\Core\Interfaces\IServiceOrderRepository;

/**
 * A bull is in one batch at a time. Every way a bull enters a service (a new or planned order, a
 * repaso bull, a replacement, a service registered after the fact) asks here, by date, not by what
 * is active today: a past-dated service must not overlap a stay already recorded in another
 * order, nor rewrite the bull's trip by landing before his last movement.
 */
final class BullPresenceGuard
{
    /** A stay that starts and does not end yet. */
    private const OPEN_END = '9999-12-31';

    public function __construct(private readonly IServiceOrderRepository $orders)
    {
    }

    /**
     * Why the bull cannot join a service on this day and stay there from then on, or null.
     * Joining on the day he left another service is a handover, not an overlap.
     */
    public function conflictJoiningOn(int $bullId, string $tag, string $day, int $companyId): ?string
    {
        $day = substr($day, 0, 10);

        $order = $this->orders->findOverlappingBullOrder($bullId, $companyId, $day, self::OPEN_END);
        if ($order !== null) {
            return "El toro {$tag} estuvo en la orden {$order} en esas fechas: un toro no puede estar en dos lotes al mismo tiempo.";
        }

        $lastMovedOn = $this->orders->findLastBullMovementDay($bullId, $companyId);
        if ($lastMovedOn !== null && $day < $lastMovedOn) {
            return "El {$this->label($day)} es anterior al último movimiento de {$tag} ({$this->label($lastMovedOn)}): "
                . 'en esa fecha el toro estaba en otro lote.';
        }

        return null;
    }

    /**
     * Why the bull cannot have stayed in a service between these two days, or null: another
     * order holds him on some of them, or he was moved elsewhere in the middle.
     */
    public function conflictStayingBetween(int $bullId, string $tag, string $from, string $until, int $companyId): ?string
    {
        $order = $this->orders->findOverlappingBullOrder($bullId, $companyId, $from, $until);
        if ($order !== null) {
            return "El toro {$tag} estuvo en la orden {$order} en esas fechas: un toro no puede estar en dos lotes al mismo tiempo.";
        }

        $movedOn = $this->orders->findBullMovementDayBetween($bullId, $companyId, $from, $until);
        if ($movedOn !== null) {
            return "{$tag} tiene un movimiento el {$this->label($movedOn)}, dentro de esas fechas: en ese momento estaba en otro lote.";
        }

        return null;
    }

    /**
     * @throws ServiceOrderDomainException
     */
    public function assertCanJoinOn(int $bullId, string $tag, string $day, int $companyId): void
    {
        $conflict = $this->conflictJoiningOn($bullId, $tag, $day, $companyId);
        if ($conflict !== null) {
            throw ServiceOrderDomainException::domainError($conflict);
        }
    }

    private function label(string $isoDay): string
    {
        return date('d/m/Y', (int) strtotime($isoDay));
    }
}

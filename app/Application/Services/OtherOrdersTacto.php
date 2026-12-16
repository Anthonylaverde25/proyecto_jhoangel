<?php

declare(strict_types=1);

namespace App\Application\Services;

use App\Core\Entities\ServiceOrderEntity;
use App\Core\Enums\FemaleReproductiveVerdict;
use App\Core\Enums\NotDiagnosedReason;
use App\Core\Enums\ServiceEntryKind;
use App\Core\Exceptions\DomainException;
use App\Core\Interfaces\IServiceOrderRepository;
use App\Core\ValueObjects\OtherServiceExposure;

/**
 * The tacto of a female that was with the bulls of more than one order: it is loaded once, in her
 * service, and the other orders are told so they can close. Her service is the latest one she was
 * chosen for; left with the bulls without planning it is never her service while there is another.
 */
final class OtherOrdersTacto
{
    /** Longer than a pregnancy: whatever came of days before that is already over. */
    private const LOOK_BACK_DAYS = 300;

    public function __construct(private readonly IServiceOrderRepository $orders)
    {
    }

    /**
     * Her days with the bulls of other orders that started before the tacto, the latest first.
     *
     * @return list<OtherServiceExposure>
     */
    public function exposuresOf(int $femaleId, ServiceOrderEntity $order, string $day): array
    {
        return array_values(array_filter(
            $this->orders->findOtherExposures([$femaleId], (int) $order->getId(), $order->getCompanyId())[$femaleId] ?? [],
            static fn (OtherServiceExposure $other): bool => $other->from < $day && !$other->endedBy(date('Y-m-d', (int) strtotime("{$day} -" . self::LOOK_BACK_DAYS . ' days')))
        ));
    }

    /**
     * The order her tacto of that day belongs to, when it is not this one.
     *
     * @param list<OtherServiceExposure> $others
     */
    public function homeElsewhere(int $femaleId, ServiceOrderEntity $order, array $others): ?OtherServiceExposure
    {
        $own = null;
        foreach ($order->getFemaleExposures() as $row) {
            if ((int) $row['female_caravan_id'] === $femaleId) {
                $own = $row;
            }
        }
        // Already checked here: a re-check stays in the order that has her verdict.
        if ($own === null || !in_array($own['reproductive_status'] ?? FemaleReproductiveVerdict::UNCHECKED->value, [FemaleReproductiveVerdict::UNCHECKED->value, FemaleReproductiveVerdict::NOT_DIAGNOSED->value], true)) {
            return null;
        }

        $home = null;
        $best = [($own['entry_kind'] ?? ServiceEntryKind::CHOSEN->value) !== ServiceEntryKind::UNPLANNED->value, substr((string) ($own['exposed_from'] ?? $order->getActualStartDate() ?? ''), 0, 10)];
        foreach ($others as $other) {
            $rank = [$other->kind !== ServiceEntryKind::UNPLANNED, $other->from];
            if ($other->pending && $other->orderStatus->acceptsDiagnosis() && $rank > $best) {
                $home = $other;
                $best = $rank;
            }
        }

        return $home;
    }

    /**
     * @param list<OtherServiceExposure> $others
     *
     * @throws DomainException the tacto belongs to another order
     */
    public function assertBelongsHere(int $femaleId, string $tag, ServiceOrderEntity $order, array $others): void
    {
        $home = $this->homeElsewhere($femaleId, $order, $others);
        if ($home !== null) {
            $from = date('d/m/Y', (int) strtotime($home->from));
            throw new DomainException("{$tag} está en el servicio {$home->orderCode} desde el {$from}: cargá ahí su tacto. En {$order->getCode()} queda como tactada en otra orden.");
        }
    }

    /**
     * Tells the other open orders that she was checked here, so none of them waits for her. An empty
     * still with the bulls of another order can get pregnant there: that one keeps waiting.
     *
     * @param list<OtherServiceExposure> $others
     */
    public function markChecked(ServiceOrderEntity $order, int $femaleId, bool $pregnant, array $others, string $day, ?int $userId): void
    {
        foreach ($others as $other) {
            if (!$other->pending || !$other->orderStatus->acceptsDiagnosis() || (!$pregnant && !$other->endedBy($day))) {
                continue;
            }
            $this->orders->recordFemaleVerdict(
                orderId: $other->orderId,
                companyId: $order->getCompanyId(),
                femaleId: $femaleId,
                roundId: $this->orders->findOrCreateDiagnosisRound($other->orderId, $order->getCompanyId(), $day),
                verdict: FemaleReproductiveVerdict::NOT_DIAGNOSED,
                diagnosedAt: $day,
                userId: $userId,
                notDiagnosedReason: NotDiagnosedReason::CHECKED_IN_OTHER_ORDER,
                notDiagnosedNotes: $order->getCode()
            );
        }
    }
}

<?php

declare(strict_types=1);

namespace App\Application\Services;

use App\Core\Entities\AnimalCategoryEntity;
use App\Core\Entities\CaravanEntity;
use App\Core\Enums\CategoryChangeCause;
use App\Core\Interfaces\ICategoryChangeRepository;
use App\Core\Services\CategoryTransitionPolicy;

/**
 * Whether one caravan may take one category by hand: the state of the animal (alive, own, not
 * working as a bull in a service), the dates of its history and the CategoryTransitionPolicy.
 * Shared by the change itself and by the list of options shown to a person or an AI client.
 */
final class CategoryChangeGuard
{
    public function __construct(
        private readonly ICategoryChangeRepository $categoryChangeRepository,
        private readonly CategoryTransitionPolicy $policy = new CategoryTransitionPolicy()
    ) {
    }

    /** Why the animal cannot change category at all today, or null. */
    public function blocked(CaravanEntity $caravan): ?string
    {
        if ($caravan->isDead()) {
            return 'está muerto';
        }

        if ($caravan->getExit() !== null) {
            return 'ya egresó del establecimiento';
        }

        return null;
    }

    /**
     * Why the change is refused, or null when it is allowed.
     *
     * @param string|null $serviceOrderCode the open service order the animal works in as a bull, if any
     */
    public function refusal(
        CaravanEntity $caravan,
        AnimalCategoryEntity $target,
        CategoryChangeCause $cause,
        string $occurredOn,
        ?string $serviceOrderCode
    ): ?string {
        $blocked = $this->blocked($caravan);
        if ($blocked !== null) {
            return $blocked;
        }

        $birthDate = $caravan->getLineage()?->getBirthDate();
        if ($birthDate !== null && $birthDate !== '' && $occurredOn < $birthDate) {
            return 'la fecha es anterior a su nacimiento (' . $this->format($birthDate) . ')';
        }

        $latest = $this->categoryChangeRepository->latestFor((int) $caravan->getId());
        if ($latest !== null && $latest->getOccurredOn() > $occurredOn) {
            return 'tiene un cambio de categoría posterior (' . $this->format($latest->getOccurredOn()) . ')';
        }

        if ($serviceOrderCode !== null && $this->policy->isBull($caravan->getCategoryCode()) && !$this->policy->isBull($target->getCode())) {
            return "trabaja en el servicio {$serviceOrderCode}: retiralo primero con «Reemplazar/retirar toro»";
        }

        return $this->policy->refusal(
            sex: $caravan->getSex(),
            fromCode: $caravan->getCategoryCode(),
            fromName: $caravan->getCategoryName() ?? 'sin categoría',
            toCode: $target->getCode(),
            toName: $target->getName(),
            toSex: $target->getSex(),
            castrationStatus: $caravan->getCastrationStatus(),
            castratedOn: $caravan->getCastration()?->castratedOn,
            hasCalved: $this->hasCalved($caravan),
            cause: $cause
        );
    }

    /** Whether the target category comes before the current one in the animal's life. */
    public function goesBack(CaravanEntity $caravan, AnimalCategoryEntity $target): bool
    {
        return $this->policy->goesBack($caravan->getCategoryCode(), $target->getCode());
    }

    /** A calving on record: a gestation closed with a calf, alive or born dead. */
    private function hasCalved(CaravanEntity $caravan): bool
    {
        foreach ($caravan->getGestations() as $gestation) {
            if (!$gestation->isCurrent() && ($gestation->getSuccess() === true || $gestation->isStillbirth())) {
                return true;
            }
        }

        return false;
    }

    private function format(string $date): string
    {
        return date('d/m/Y', (int) strtotime($date));
    }
}

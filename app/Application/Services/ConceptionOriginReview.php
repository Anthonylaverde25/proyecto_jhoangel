<?php

declare(strict_types=1);

namespace App\Application\Services;

use App\Core\Entities\ServiceOrderEntity;
use App\Core\Enums\ConceptionOrigin;
use App\Core\Enums\FemaleReproductiveVerdict;
use App\Core\Enums\NotDiagnosedReason;
use App\Core\Exceptions\ConceptionOriginException;
use App\Core\Interfaces\ICaravanRepository;
use App\Core\Interfaces\IServiceOrderPlaceRepository;
use App\Core\Interfaces\IServiceOrderRepository;
use App\Core\Services\ConceptionOriginCheck;
use App\Core\ValueObjects\OtherServiceExposure;

/**
 * «¿Cuándo se preñaron?», asked when the order of the tacto closes: pregnant females whose months
 * do not fit this service and do fit the days they were with other bulls before it. The user says
 * it, per question or per animal; nothing is suggested and the order does not close without it.
 *
 * BEFORE moves the pregnancy to that order with every possible sire, and here she leaves the rate:
 * she was already pregnant. IN_SERVICE leaves everything where it is.
 */
final class ConceptionOriginReview
{
    private const MONTHS = ['enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];

    public function __construct(
        private readonly IServiceOrderRepository $orders,
        private readonly IServiceOrderPlaceRepository $places,
        private readonly ICaravanRepository $caravans,
    ) {
    }

    /**
     * The questions of the order, with the verdicts recorded and the ones about to be loaded.
     *
     * @param array<int, array{is_pregnant: bool, months: ?float}> $loading by female, replacing her recorded verdict
     * @return list<array{key: string, order_id: int, order_code: string, title: string, context: list<string>, options: list<array{value: string, label: string}>, females: list<array{caravan_id: int, identification: string, months: float}>}>
     */
    public function questions(ServiceOrderEntity $order, array $loading = [], ?string $loadingDay = null): array
    {
        $orderId = (int) $order->getId();
        $pregnant = [];
        foreach ($this->orders->getDiagnosisDetail($orderId, $order->getCompanyId())['females'] as $female) {
            $id = (int) $female['female_caravan_id'];
            $isPregnant = $female['reproductive_status'] === FemaleReproductiveVerdict::PREGNANT->value;
            $months = $female['gestation_months'];
            $day = (string) $female['diagnosed_at'];
            if (isset($loading[$id])) {
                $isPregnant = $loading[$id]['is_pregnant'];
                $months = $loading[$id]['months'];
                $day = (string) $loadingDay;
            }
            if ($isPregnant && $months !== null) {
                $pregnant[$id] = ['identification' => (string) $female['identification'], 'months' => (float) $months, 'day' => $day];
            }
        }
        if ($pregnant === []) {
            return [];
        }

        $groups = [];
        $exposures = $this->orders->findOtherExposures(array_keys($pregnant), $orderId, $order->getCompanyId());
        foreach ($pregnant as $femaleId => $female) {
            $window = isset($exposures[$femaleId]) ? $order->getServiceWindowFor($femaleId, $female['day']) : null;
            if ($window === null) {
                continue;
            }
            $earlier = array_values(array_filter($exposures[$femaleId], static fn (OtherServiceExposure $e): bool => $e->from < $window['from']));
            $before = ConceptionOriginCheck::earlierThatFits($female['day'], $female['months'], $window, $earlier);
            if ($before === null) {
                continue;
            }
            $key = "{$before->orderId}:{$before->from}";
            $groups[$key] ??= ['exposure' => $before, 'from' => $window['from'], 'females' => []];
            $groups[$key]['females'][] = ['caravan_id' => $femaleId, 'identification' => $female['identification'], 'months' => $female['months']];
        }

        return array_map(fn (string $key): array => $this->question($key, $groups[$key], $order), array_keys($groups));
    }

    /**
     * Writes each answer: call inside the closing's transaction, with the verdicts already loaded.
     *
     * @param array<int, ConceptionOrigin> $answers by female
     *
     * @throws ConceptionOriginException a question without an answer for every female
     */
    public function apply(ServiceOrderEntity $order, array $answers, string $day, int $userId): void
    {
        $questions = $this->questions($order);
        $missing = [];
        foreach ($questions as $question) {
            $open = array_diff(array_column($question['females'], 'caravan_id'), array_keys($answers));
            if ($open !== []) {
                $missing["conception_origins.{$question['key']}"] = ["Decí cuándo se preñaron: {$question['title']}."];
            }
        }
        if ($missing !== []) {
            throw ConceptionOriginException::many($missing);
        }

        foreach ($questions as $question) {
            $before = array_values(array_filter($question['females'], static fn (array $f): bool => $answers[$f['caravan_id']] === ConceptionOrigin::BEFORE));
            $here = array_values(array_filter($question['females'], static fn (array $f): bool => $answers[$f['caravan_id']] === ConceptionOrigin::IN_SERVICE));
            foreach ($before as $female) {
                $this->moveToEarlier($order, $question['order_id'], $female['caravan_id'], $day, $userId);
            }
            $this->note($order, $question, $before, "Se preñaron antes de este servicio, en {$question['order_code']}", "Se preñaron acá, según el cierre de {$order->getCode()}", $userId);
            $this->note($order, $question, $here, "Se preñaron en este servicio aunque los meses apuntan a {$question['order_code']}", "Se preñaron en {$order->getCode()}, según su cierre", $userId);
            if ($before !== []) {
                $this->orders->refreshFinalPregnancyRate($question['order_id'], $order->getCompanyId());
            }
        }
    }

    private function moveToEarlier(ServiceOrderEntity $order, int $earlierOrderId, int $femaleId, string $day, int $userId): void
    {
        $companyId = $order->getCompanyId();
        $caravan = $this->caravans->findById($femaleId);
        $gestation = $caravan?->getActiveGestation();
        if ($caravan === null || $gestation === null) {
            return;
        }
        $row = $this->orders->findFemaleVerdict((int) $order->getId(), $femaleId);
        $tacto = $row['diagnosed_at'] ?? $day;

        $gestation->moveToService($earlierOrderId);
        $this->caravans->save($caravan);

        $this->orders->recordFemaleVerdict(
            orderId: $earlierOrderId,
            companyId: $companyId,
            femaleId: $femaleId,
            roundId: $this->orders->findOrCreateDiagnosisRound($earlierOrderId, $companyId, $tacto),
            verdict: FemaleReproductiveVerdict::PREGNANT,
            diagnosedAt: $tacto,
            userId: $userId,
            gestationId: $gestation->getId(),
            gestationStage: $gestation->getGestationStage()?->value,
            gestationMonths: $gestation->getGestationMonths()
        );
        $this->orders->recordFemaleVerdict(
            orderId: (int) $order->getId(),
            companyId: $companyId,
            femaleId: $femaleId,
            roundId: $this->orders->findOrCreateDiagnosisRound((int) $order->getId(), $companyId, $tacto),
            verdict: FemaleReproductiveVerdict::NOT_DIAGNOSED,
            diagnosedAt: $tacto,
            userId: $userId,
            notDiagnosedReason: NotDiagnosedReason::PREGNANT_BEFORE_SERVICE,
            notDiagnosedNotes: $this->orders->findById($earlierOrderId, $companyId)?->getCode()
        );
    }

    /** @param list<array{caravan_id: int, identification: string, months: float}> $females */
    private function note(ServiceOrderEntity $order, array $question, array $females, string $here, string $there, int $userId): void
    {
        if ($females === []) {
            return;
        }
        $tags = implode(', ', array_column($females, 'identification'));
        $this->orders->addHistoryNote((int) $order->getId(), $order->getCompanyId(), $userId, "{$here}: {$tags}.");
        $this->orders->addHistoryNote($question['order_id'], $order->getCompanyId(), $userId, "{$there}: {$tags}.");
    }

    /**
     * @param array{exposure: OtherServiceExposure, from: string, females: list<array{caravan_id: int, identification: string, months: float}>} $group
     * @return array<string, mixed>
     */
    private function question(string $key, array $group, ServiceOrderEntity $order): array
    {
        $exposure = $group['exposure'];
        $femaleId = $group['females'][0]['caravan_id'];
        $count = count($group['females']);
        $one = $count === 1;
        $earlier = $this->orders->findById($exposure->orderId, $order->getCompanyId());
        $bulls = self::bulls($order, $femaleId);
        $earlierBulls = $earlier !== null ? self::bulls($earlier, $femaleId) : null;
        $paddock = $this->paddockDuring($exposure, $order->getCompanyId());

        $with = $earlierBulls ?? "los toros de {$exposure->orderCode}";
        $where = $paddock !== null ? "en {$paddock} con {$with}" : "con {$with}";
        $service = $bulls !== null ? "El servicio con {$bulls}" : "El servicio {$order->getCode()}";

        return [
            'key' => $key,
            'order_id' => $exposure->orderId,
            'order_code' => $exposure->orderCode,
            'title' => ($one ? "{$group['females'][0]['identification']} está preñada" : "{$count} hembras están preñadas") . ' de ' . self::monthsOf($group['females']),
            'context' => [
                "{$service} empezó el " . self::dayName($group['from']) . ', así que ya ' . ($one ? 'estaría preñada' : 'estarían preñadas') . ' cuando empezó.',
                'Del ' . self::dayName($exposure->from) . ' al ' . self::dayName($exposure->until ?? $group['from']) . ($one ? ' estuvo ' : ' estuvieron ') . "{$where}.",
            ],
            'options' => [
                ['value' => ConceptionOrigin::BEFORE->value, 'label' => ($paddock !== null ? "En {$paddock}, cuando " : 'Cuando ') . ($one ? 'estuvo' : 'estuvieron') . " con {$with}"],
                ['value' => ConceptionOrigin::IN_SERVICE->value, 'label' => 'En ' . mb_strtolower(mb_substr($service, 0, 1)) . mb_substr($service, 1) . ': los meses son aproximados'],
            ],
            'females' => $group['females'],
        ];
    }

    /** «TR-01 y TR-02»: the bulls she was with in that order; null when they are not known or many. */
    private static function bulls(ServiceOrderEntity $order, int $femaleId): ?string
    {
        $ids = $order->getSireCandidateIdsFor($femaleId);
        $tags = [];
        foreach ($order->getMaleDetails() as $male) {
            if (in_array((int) $male['male_caravan_id'], $ids, true) && ($male['identification'] ?? null) !== null) {
                $tags[(int) $male['male_caravan_id']] = (string) $male['identification'];
            }
        }
        if ($tags === [] || count($tags) > 4) {
            return null;
        }
        $last = array_pop($tags);

        return $tags === [] ? $last : implode(', ', $tags) . " y {$last}";
    }

    private function paddockDuring(OtherServiceExposure $exposure, int $companyId): ?string
    {
        foreach ($this->places->locationsOf($exposure->orderId, $companyId) as $location) {
            if ($location->enteredOn <= $exposure->from && ($location->leftOn === null || $location->leftOn >= ($exposure->until ?? $exposure->from))) {
                return $location->paddockName;
            }
        }

        return null;
    }

    /** @param list<array{caravan_id: int, identification: string, months: float}> $females */
    private static function monthsOf(array $females): string
    {
        $months = array_column($females, 'months');
        $say = static fn (float $value): string => rtrim(rtrim(number_format($value, 1, ',', ''), '0'), ',');

        return min($months) === max($months)
            ? $say(min($months)) . (min($months) === 1.0 ? ' mes' : ' meses')
            : "entre {$say(min($months))} y {$say(max($months))} meses";
    }

    private static function dayName(string $day): string
    {
        return (int) substr($day, 8, 2) . ' de ' . self::MONTHS[(int) substr($day, 5, 2) - 1];
    }
}

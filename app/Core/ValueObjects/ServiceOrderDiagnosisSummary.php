<?php

declare(strict_types=1);

namespace App\Core\ValueObjects;

use App\Core\Entities\ServiceOrderEntity;
use App\Core\Enums\FemaleReproductiveVerdict;
use App\Core\Enums\NotDiagnosedReason;
use App\Core\Enums\ServiceEntryKind;
use App\Core\Services\EmptyVerdictValidity;

/**
 * Where the pregnancy diagnosis of a service order stands, computed from the current verdict of
 * each female. Nothing here is stored: counters kept on the order would drift.
 *
 * A provisional empty (scanned while still exposed to the bulls) is not final: it counts as
 * pending and stays out of the rate. An empty to confirm is final but was scanned before an early
 * pregnancy is detectable (her last day with the bull + 45): it counts as empty and is suggested
 * for a re-check, without holding the closing.
 *
 * The totals cover every female, because all of them need a result to close. The rate only covers
 * the ones that entered by decision: the females left with the bulls without planning it are told
 * apart, and make the rate only when nobody in the order was chosen.
 */
final class ServiceOrderDiagnosisSummary
{
    /**
     * @param int[] $pendingFemaleIds
     * @param int[] $provisionalEmptyFemaleIds
     */
    private function __construct(
        private readonly int $total,
        private readonly int $unchecked,
        private readonly int $pregnant,
        private readonly int $empty,
        private readonly int $provisionalEmpty,
        private readonly int $notDiagnosed,
        private readonly int $exited,
        private readonly array $pendingFemaleIds,
        private readonly array $provisionalEmptyFemaleIds,
        private readonly int $notInseminated = 0,
        /** @var array<int, string> female id => day from which she can be scanned again */
        private readonly array $emptiesToConfirm = [],
        private readonly int $ratedPregnant = 0,
        private readonly int $ratedEmpty = 0,
        /** @var array{total: int, pregnant: int, empty: int, pending: int, other: int}|null */
        private readonly ?array $unplanned = null,
        private readonly int $inOtherOrder = 0
    ) {
    }

    /**
     * @param array<int, array{female_caravan_id: int, exposed_until: ?string, reproductive_status: ?string, diagnosed_at: ?string}> $females
     * @param string|null $exposureEndsOn closing day of the order: ends the exposures still open
     */
    public static function fromFemales(array $females, ?string $exposureEndsOn = null): self
    {
        return self::tally(
            $females,
            static fn (array $female): bool => EmptyVerdictValidity::isFinal($female['diagnosed_at'] ?? null, $female['exposed_until'] ?? null, $exposureEndsOn),
            0,
            static fn (array $female): ?string => EmptyVerdictValidity::confirmFrom(
                $female['exposed_until'] ?? $exposureEndsOn,
                ServiceOrderEntity::SUGGESTED_DIAGNOSIS_DELAY_DAYS
            )
        );
    }

    /**
     * An AI order (semen S-B). Without repaso bulls nobody but the straws served the females: an
     * empty scanned after her last insemination is final (IA11), and a female never inseminated was
     * not served, so she is neither scanned nor counted (IA12). With repaso bulls every female shared
     * the paddock with them and the natural rule applies.
     *
     * @param array<int, array{female_caravan_id: int, exposed_until: ?string, reproductive_status: ?string, diagnosed_at: ?string, last_insemination_on?: ?string}> $females
     */
    public static function fromInseminatedFemales(array $females, bool $hadRepasoBulls, ?string $exposureEndsOn = null): self
    {
        if ($hadRepasoBulls) {
            return self::fromFemales($females, $exposureEndsOn);
        }

        $served = [];
        $notInseminated = 0;
        foreach ($females as $female) {
            if (($female['last_insemination_on'] ?? null) === null) {
                $notInseminated++;
                continue;
            }
            $served[] = $female;
        }

        return self::tally(
            $served,
            static fn (array $female): bool => EmptyVerdictValidity::isFinalAfterInsemination($female['diagnosed_at'] ?? null, $female['last_insemination_on'] ?? null),
            $notInseminated,
            static fn (array $female): ?string => EmptyVerdictValidity::confirmFrom(
                $female['last_insemination_on'] ?? null,
                ServiceOrderEntity::SUGGESTED_AI_DIAGNOSIS_DELAY_DAYS
            )
        );
    }

    /**
     * @param array<int, array<string, mixed>> $females
     * @param callable(array<string, mixed>): bool $emptyIsFinal
     * @param callable(array<string, mixed>): ?string $confirmFromOf
     */
    private static function tally(array $females, callable $emptyIsFinal, int $notInseminated, callable $confirmFromOf): self
    {
        $toConfirm = [];
        $unchecked = $pregnant = $empty = $provisional = $notDiagnosed = $inOtherOrder = $exited = 0;
        $pending = [];
        $provisionalIds = [];

        $isUnplanned = static fn (array $female): bool => ($female['entry_kind'] ?? null) === ServiceEntryKind::UNPLANNED->value;
        $unplannedTotal = count(array_filter($females, $isUnplanned));
        // Nobody chosen: the whole order is an unplanned exposure and its rate is the only one there is.
        $apart = $unplannedTotal > 0 && $unplannedTotal < count($females);
        $unplanned = ['total' => $unplannedTotal, 'pregnant' => 0, 'empty' => 0, 'pending' => 0, 'other' => 0];

        foreach ($females as $female) {
            $id = (int) $female['female_caravan_id'];
            $before = [$pregnant, $empty, count($pending)];
            $verdict = FemaleReproductiveVerdict::tryFrom((string) ($female['reproductive_status'] ?? ''))
                ?? FemaleReproductiveVerdict::UNCHECKED;

            switch ($verdict) {
                case FemaleReproductiveVerdict::PREGNANT:
                    $pregnant++;
                    break;
                case FemaleReproductiveVerdict::EMPTY:
                    if ($emptyIsFinal($female)) {
                        $empty++;
                        $confirmFrom = $confirmFromOf($female);
                        if (EmptyVerdictValidity::isToConfirm($female['diagnosed_at'] ?? null, $confirmFrom)) {
                            $toConfirm[$id] = (string) $confirmFrom;
                        }
                    } else {
                        $provisional++;
                        $provisionalIds[] = $id;
                        $pending[] = $id;
                    }
                    break;
                case FemaleReproductiveVerdict::NOT_DIAGNOSED:
                    $notDiagnosed++;
                    $inOtherOrder += NotDiagnosedReason::tryFrom((string) ($female['not_diagnosed_reason'] ?? ''))?->countsInOtherOrder() ? 1 : 0;
                    break;
                case FemaleReproductiveVerdict::EXITED:
                    $exited++;
                    break;
                default:
                    $unchecked++;
                    $pending[] = $id;
            }

            if ($apart && $isUnplanned($female)) {
                $figure = match (true) {
                    $pregnant > $before[0] => 'pregnant',
                    $empty > $before[1] => 'empty',
                    count($pending) > $before[2] => 'pending',
                    default => 'other',
                };
                $unplanned[$figure]++;
            }
        }

        return new self(
            count($females),
            $unchecked,
            $pregnant,
            $empty,
            $provisional,
            $notDiagnosed,
            $exited,
            $pending,
            $provisionalIds,
            $notInseminated,
            $toConfirm,
            $pregnant - $unplanned['pregnant'],
            $empty - $unplanned['empty'],
            $apart ? $unplanned : null,
            $inOtherOrder
        );
    }

    /** Females of an AI order never inseminated (no repaso): not scanned, not counted. */
    public function getNotInseminated(): int
    {
        return $this->notInseminated;
    }

    public function getTotal(): int
    {
        return $this->total;
    }

    public function getPregnant(): int
    {
        return $this->pregnant;
    }

    public function getEmpty(): int
    {
        return $this->empty;
    }

    /** Females without a final verdict: unchecked plus provisional empties. */
    public function pendingCount(): int
    {
        return count($this->pendingFemaleIds);
    }

    /** @return int[] */
    public function getPendingFemaleIds(): array
    {
        return $this->pendingFemaleIds;
    }

    /** Females with a final verdict (or resolved without one). */
    public function evaluatedCount(): int
    {
        return $this->pregnant + $this->empty + $this->notDiagnosed + $this->exited;
    }

    /**
     * Pregnant over pregnant + final empty of the females that entered by decision, in percent. Null
     * while none of them has a final verdict.
     */
    public function pregnancyRate(): ?float
    {
        $denominator = $this->ratedPregnant + $this->ratedEmpty;
        if ($denominator === 0) {
            return null;
        }

        return round($this->ratedPregnant * 100 / $denominator, 2);
    }

    /** Pregnant females of the rate. */
    public function getRatedPregnant(): int
    {
        return $this->ratedPregnant;
    }

    /** Final empties of the rate. */
    public function getRatedEmpty(): int
    {
        return $this->ratedEmpty;
    }

    /**
     * The females left with the bulls without planning it, when the order also has chosen ones.
     * `other` had no diagnosis here: it was checked in another order, not gathered, or it left.
     *
     * @return array{total: int, pregnant: int, empty: int, pending: int, other: int}|null
     */
    public function getUnplanned(): ?array
    {
        return $this->unplanned;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'total' => $this->total,
            'unchecked' => $this->unchecked,
            'pregnant' => $this->pregnant,
            'empty' => $this->empty,
            'provisional_empty' => $this->provisionalEmpty,
            'not_diagnosed' => $this->notDiagnosed,
            // Of those, the ones whose verdict counts in another order.
            'in_other_order' => $this->inOtherOrder,
            'exited' => $this->exited,
            'evaluated' => $this->evaluatedCount(),
            'pending' => $this->pendingCount(),
            'pending_female_ids' => $this->pendingFemaleIds,
            'provisional_empty_female_ids' => $this->provisionalEmptyFemaleIds,
            'partial_rate' => $this->pregnancyRate(),
            // What the rate is made of, and the exposure nobody planned, out of it.
            'rated_pregnant' => $this->ratedPregnant,
            'rated_empty' => $this->ratedEmpty,
            'unplanned' => $this->unplanned,
            // Final empties scanned too early: suggested for a re-check, never holding the closing.
            'empty_to_confirm' => count($this->emptiesToConfirm),
            'empty_to_confirm_female_ids' => array_keys($this->emptiesToConfirm),
            'empty_to_confirm_ready' => count(array_filter($this->emptiesToConfirm, static fn (string $from): bool => $from <= date('Y-m-d'))),
            // AI without repaso: females never inseminated, out of the total and of the rate (IA12).
            'not_inseminated' => $this->notInseminated,
        ];
    }
}

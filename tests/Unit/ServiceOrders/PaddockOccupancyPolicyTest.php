<?php

declare(strict_types=1);

namespace Tests\Unit\ServiceOrders;

use App\Core\Services\CastrationPolicy;
use App\Core\Services\PaddockOccupancyPolicy;
use App\Core\Services\SireEligibility;
use App\Core\ValueObjects\Place\PlaceAnimal;
use App\Core\ValueObjects\Place\PlaceBatch;
use App\Core\ValueObjects\Place\PlaceDecision;
use App\Core\ValueObjects\Place\PlaceGroup;
use App\Core\ValueObjects\Place\PlaceSnapshot;
use App\Core\ValueObjects\SireFacts;
use PHPUnit\Framework\TestCase;

/**
 * The co-occupancy matrix (analysis 03 §2, P12): what each kind of occupant does to the start.
 */
class PaddockOccupancyPolicyTest extends TestCase
{
    private const DAY = '2026-12-15';

    private PaddockOccupancyPolicy $policy;
    private int $nextId = 1;

    protected function setUp(): void
    {
        parent::setUp();
        $this->policy = new PaddockOccupancyPolicy(new SireEligibility(new CastrationPolicy()));
    }

    public function test_a_place_with_only_the_served_batch_starts_without_questions(): void
    {
        $groups = $this->review($this->served('Vientres 1', [$this->cow(), $this->cow()]));

        $this->assertSame([PlaceGroup::SERVED], $this->kinds($groups));
        $this->assertSame(2, $groups[0]->counts['apt']);
        $this->assertSame([], $this->policy->unresolved($groups, []));
    }

    public function test_pregnant_cows_calves_at_foot_and_young_males_are_only_shown(): void
    {
        $groups = $this->review(
            $this->served('Vientres 1', [$this->cow(), $this->cow(pregnant: true), $this->calf(), $this->male(birth: '2026-08-01')]),
            $this->other('Preñadas', [$this->cow(pregnant: true)]),
        );

        $this->assertSame([PlaceGroup::SERVED, PlaceGroup::BYSTANDERS], $this->kinds($groups));
        $this->assertSame(['apt' => 1, 'unfit' => 0, 'pregnant' => 1, 'calves_at_foot' => 1, 'other_males' => 1], $groups[0]->counts);
        $this->assertSame([], $this->policy->unresolved($groups, []));
    }

    public function test_unfit_females_inside_the_served_batch_wait_to_be_set_aside_or_accepted(): void
    {
        $groups = $this->review($this->served('Vientres 1', [
            $this->cow(),
            $this->cow(eligible: false, label: 'Sin desarrollo / se retiene sin servicio'),
            $this->calf(nursing: false),
        ]));

        $unfit = $this->group($groups, PlaceGroup::UNFIT_IN_SERVED);
        $this->assertSame(PlaceGroup::DECIDE, $unfit->severity);
        $this->assertSame([PlaceGroup::SET_ASIDE, PlaceGroup::ACCEPT], $unfit->options);
        $this->assertSame(PlaceGroup::SET_ASIDE, $unfit->default);
        $this->assertSame(['Sin desarrollo / se retiene sin servicio', 'Ternera destetada'], array_column($unfit->caravans, 'reason'));

        $this->assertArrayHasKey($unfit->key, $this->policy->unresolved($groups, []));
        $this->assertSame([], $this->policy->unresolved($groups, [new PlaceDecision($unfit->key, PlaceGroup::ACCEPT)]));
    }

    public function test_another_breeding_batch_may_be_included_moved_or_left_for_another_place(): void
    {
        $groups = $this->review(
            $this->served('Vientres 1', [$this->cow()]),
            $this->other('Vientres 2', [$this->cow(), $this->cow()]),
        );

        $other = $this->group($groups, PlaceGroup::OTHER_BATCH);
        $this->assertSame([PlaceGroup::INCLUDE, PlaceGroup::MOVE, PlaceGroup::CHANGE_PLACE], $other->options);
        $this->assertSame(PlaceGroup::INCLUDE, $other->default);
        $this->assertSame(
            'Para hacer el servicio en otro lugar, cambiá el lugar antes de iniciar.',
            $this->policy->unresolved($groups, [new PlaceDecision($other->key, PlaceGroup::CHANGE_PLACE)])[$other->key]
        );
        $this->assertArrayHasKey($other->key, $this->policy->unresolved($groups, [new PlaceDecision($other->key, PlaceGroup::ACCEPT)]));
    }

    public function test_a_rearing_batch_in_the_paddock_is_moved_or_accepted_never_included(): void
    {
        $groups = $this->review(
            $this->served('Vientres 1', [$this->cow()]),
            $this->other('Vaquillonas de Recría', [$this->cow(), $this->cow()], breeding: false, activity: 'Recría'),
        );

        $other = $this->group($groups, PlaceGroup::OTHER_BATCH);
        $this->assertSame([PlaceGroup::MOVE, PlaceGroup::CHANGE_PLACE, PlaceGroup::ACCEPT], $other->options);
        $this->assertSame(PlaceGroup::MOVE, $other->default);
        $this->assertSame(['Lote de Recría', 'Lote de Recría'], array_column($other->caravans, 'reason'));
    }

    public function test_calves_with_no_mother_on_record_are_asked_about_and_never_taken_as_at_foot(): void
    {
        $groups = $this->review(
            $this->served('Vientres 1', [$this->cow(), $this->calf()]),
            $this->other('Recría', [$this->calf(nursing: null), $this->calf(nursing: null), $this->male(category: 'NOVILLITO')], breeding: false, activity: 'Recría'),
        );

        $this->assertSame([PlaceGroup::SERVED, PlaceGroup::OTHER_BATCH], $this->kinds($groups));
        $this->assertSame(1, $groups[0]->counts['calves_at_foot']);
        $this->assertSame(PlaceGroup::DECIDE, $groups[1]->severity);
        $this->assertSame(PlaceGroup::MOVE, $groups[1]->default);
        $this->assertSame(['Ternera sin madre registrada', 'Ternera sin madre registrada'], array_column($groups[1]->caravans, 'reason'));
        $this->assertSame(0, $groups[1]->counts['calves_at_foot']);
        $this->assertCount(2, $this->policy->exposableFemales($this->other('Recría', [$this->calf(nursing: null), $this->calf(nursing: false), $this->calf()])));
    }

    public function test_fertile_males_and_quarantine_stop_the_start_and_another_order_is_only_told(): void
    {
        $groups = $this->review(
            $this->served('Vientres 1', [$this->cow(), $this->male(birth: '2024-01-01')]),
            $this->other('Cuarentena', [$this->cow()], quarantine: true),
            otherOrder: 'SO-2026-004',
        );

        $this->assertSame([PlaceGroup::OTHER_ORDER, PlaceGroup::FERTILE_MALES, PlaceGroup::SERVED, PlaceGroup::QUARANTINE], $this->kinds($groups));
        $blocked = array_filter($groups, static fn (PlaceGroup $g): bool => $g->severity === PlaceGroup::BLOCK);
        $this->assertCount(2, $blocked);
        $this->assertSame(PlaceGroup::INFO, $groups[0]->severity);
        $this->assertStringContainsString('quedan juntos', $groups[0]->message);
        $this->assertCount(2, $this->policy->unresolved($groups, []));
    }

    public function test_the_orders_own_bulls_castrated_males_and_calves_are_no_conflict(): void
    {
        $bull = $this->male(birth: '2022-01-01');
        $groups = $this->review(
            $this->served('Vientres 1', [
                $this->cow(),
                $bull,
                $this->male(birth: '2022-01-01', castratedOn: '2023-01-01'),
                $this->male(category: 'TERNERO'),
            ]),
            bullIds: [$bull->id],
        );

        $this->assertSame([PlaceGroup::SERVED], $this->kinds($groups));
        $this->assertSame(2, $groups[0]->counts['other_males']);
    }

    /** @param list<int> $bullIds */
    private function review(PlaceBatch $served, ?PlaceBatch $other = null, ?string $otherOrder = null, array $bullIds = []): array
    {
        return $this->policy->review(new PlaceSnapshot(7, 'Potrero Sur', $otherOrder, self::DAY, array_values(array_filter([$served, $other])), $bullIds));
    }

    /** @param list<PlaceAnimal> $animals */
    private function served(string $name, array $animals): PlaceBatch
    {
        return new PlaceBatch($this->nextId++, $name, true, false, true, true, 'Cría', $animals);
    }

    /** @param list<PlaceAnimal> $animals */
    private function other(string $name, array $animals, bool $breeding = true, string $activity = 'Cría', bool $quarantine = false): PlaceBatch
    {
        return new PlaceBatch($this->nextId++, $name, false, $quarantine, $breeding, $breeding, $activity, $animals);
    }

    private function cow(bool $pregnant = false, bool $eligible = true, ?string $label = null): PlaceAnimal
    {
        $id = $this->nextId++;

        return new PlaceAnimal($id, "V-{$id}", true, true, $eligible, $label, $pregnant, null);
    }

    private function calf(?bool $nursing = true): PlaceAnimal
    {
        $id = $this->nextId++;

        return new PlaceAnimal($id, "T-{$id}", true, false, true, null, false, $nursing);
    }

    private function male(?string $birth = null, ?string $castratedOn = null, ?string $category = 'TORO'): PlaceAnimal
    {
        $id = $this->nextId++;

        return new PlaceAnimal($id, "M-{$id}", false, true, true, null, false, null, new SireFacts($id, "M-{$id}", $category, $category, $birth, $castratedOn));
    }

    /**
     * @param list<PlaceGroup> $groups
     * @return list<string>
     */
    private function kinds(array $groups): array
    {
        return array_map(static fn (PlaceGroup $g): string => $g->kind, $groups);
    }

    /** @param list<PlaceGroup> $groups */
    private function group(array $groups, string $kind): PlaceGroup
    {
        foreach ($groups as $group) {
            if ($group->kind === $kind) {
                return $group;
            }
        }
        $this->fail("No {$kind} group.");
    }
}

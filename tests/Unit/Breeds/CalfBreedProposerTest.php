<?php

declare(strict_types=1);

namespace Tests\Unit\Breeds;

use App\Core\Enums\CalfBreedMissingReason;
use App\Core\Services\CalfBreedProposer;
use App\Core\ValueObjects\BreedComposition;
use App\Core\ValueObjects\BreedPurityThreshold;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class CalfBreedProposerTest extends TestCase
{
    private const ANGUS = 1;
    private const HEREFORD = 2;
    private const BRANGUS = 3;
    private const BRAHMAN = 4;
    private const CRUZA = 9;

    private CalfBreedProposer $proposer;
    private BreedPurityThreshold $default;

    protected function setUp(): void
    {
        parent::setUp();
        $this->proposer = new CalfBreedProposer();
        $this->default = new BreedPurityThreshold();
    }

    public function test_angus_by_angus_is_angus_whole(): void
    {
        $angus = BreedComposition::ofBreed(self::ANGUS);
        $proposal = $this->proposer->propose($angus, [$angus], $this->default, self::CRUZA);

        $this->assertSame(self::ANGUS, $proposal->breedId);
        $this->assertFalse($proposal->byThreshold);
        $this->assertTrue($proposal->composition->isWholly(self::ANGUS));
        $this->assertNull($proposal->reason);
    }

    public function test_hereford_by_angus_is_cruza_half_and_half(): void
    {
        $proposal = $this->proposer->propose(BreedComposition::ofBreed(self::HEREFORD), [BreedComposition::ofBreed(self::ANGUS)], $this->default, self::CRUZA);

        $this->assertSame(self::CRUZA, $proposal->breedId);
        $this->assertSame([self::ANGUS => 32768, self::HEREFORD => 32768], $proposal->composition->shares());
    }

    public function test_absorption_reaches_angus_by_threshold_in_the_fourth_generation(): void
    {
        $angus = BreedComposition::ofBreed(self::ANGUS);
        $dam = BreedComposition::ofBreed(self::HEREFORD);
        $expected = [
            1 => [32768, self::CRUZA, false],
            2 => [49152, self::CRUZA, false],
            3 => [57344, self::CRUZA, false],
            4 => [61440, self::ANGUS, true],
            5 => [63488, self::ANGUS, true],
        ];

        foreach ($expected as $generation => [$share, $breedId, $byThreshold]) {
            $proposal = $this->proposer->propose($dam, [$angus], $this->default, self::CRUZA);
            $this->assertSame($share, $proposal->composition->shareOf(self::ANGUS), "generation {$generation}");
            $this->assertSame($breedId, $proposal->breedId, "generation {$generation}");
            $this->assertSame($byThreshold, $proposal->byThreshold, "generation {$generation}");
            $dam = $proposal->composition;
        }
    }

    public function test_the_threshold_of_the_company_decides(): void
    {
        $dam = BreedComposition::fromShares([self::ANGUS => 57344, self::HEREFORD => 8192]);
        $sire = BreedComposition::ofBreed(self::ANGUS);

        $this->assertSame(self::CRUZA, $this->proposer->propose($dam, [$sire], new BreedPurityThreshold(BreedPurityThreshold::WHOLE), self::CRUZA)->breedId);

        $threeQuarters = BreedComposition::fromShares([self::ANGUS => 49152, self::HEREFORD => 16384]);
        $proposal = $this->proposer->propose($threeQuarters, [$sire], new BreedPurityThreshold(BreedPurityThreshold::SEVEN_EIGHTHS), self::CRUZA);
        $this->assertSame(self::ANGUS, $proposal->breedId);
        $this->assertTrue($proposal->byThreshold);
    }

    public function test_sin_detalle_is_never_proposed_and_absorbs_like_any_breed(): void
    {
        $angus = BreedComposition::ofBreed(self::ANGUS);
        $dam = BreedComposition::unknownCross();
        for ($generation = 1; $generation <= 4; $generation++) {
            $proposal = $this->proposer->propose($dam, [$angus], $this->default, self::CRUZA);
            $dam = $proposal->composition;
        }

        $this->assertSame(61440, $proposal->composition->shareOf(self::ANGUS));
        $this->assertSame(4096, $proposal->composition->shareOf(BreedComposition::UNKNOWN));
        $this->assertSame(self::ANGUS, $proposal->breedId);

        $wholeUnknown = $this->proposer->declare(BreedComposition::unknownCross(), new BreedPurityThreshold(BreedPurityThreshold::SEVEN_EIGHTHS), self::CRUZA);
        $this->assertSame(self::CRUZA, $wholeUnknown->breedId);
    }

    public function test_a_synthetic_counts_as_one_and_is_never_formed_from_its_origins(): void
    {
        $brangus = BreedComposition::ofBreed(self::BRANGUS);
        $this->assertSame(self::BRANGUS, $this->proposer->propose($brangus, [$brangus], $this->default, self::CRUZA)->breedId);

        $f1 = $this->proposer->propose(BreedComposition::ofBreed(self::ANGUS), [BreedComposition::ofBreed(self::BRAHMAN)], $this->default, self::CRUZA);
        $this->assertSame(self::CRUZA, $f1->breedId);
        $fiveEighths = $this->proposer->propose($f1->composition, [BreedComposition::fromShares([self::ANGUS => 49152, self::BRAHMAN => 16384])], $this->default, self::CRUZA);
        $this->assertSame(self::CRUZA, $fiveEighths->breedId);
        $this->assertSame(40960, $fiveEighths->composition->shareOf(self::ANGUS));
    }

    public function test_possible_sires_alike_propose_and_different_wait_for_the_sire(): void
    {
        $angus = BreedComposition::ofBreed(self::ANGUS);
        $same = $this->proposer->propose($angus, [$angus, BreedComposition::ofBreed(self::ANGUS)], $this->default, self::CRUZA);
        $this->assertSame(self::ANGUS, $same->breedId);

        $different = $this->proposer->propose($angus, [$angus, BreedComposition::ofBreed(self::HEREFORD)], $this->default, self::CRUZA);
        $this->assertNull($different->breedId);
        $this->assertNull($different->composition);
        $this->assertSame(CalfBreedMissingReason::SIRE_PENDING, $different->reason);

        $oneWithoutBreed = $this->proposer->propose($angus, [$angus, null], $this->default, self::CRUZA);
        $this->assertSame(CalfBreedMissingReason::SIRE_PENDING, $oneWithoutBreed->reason);
    }

    public function test_missing_reasons(): void
    {
        $angus = BreedComposition::ofBreed(self::ANGUS);

        $this->assertSame(CalfBreedMissingReason::DAM_WITHOUT_BREED, $this->proposer->propose(null, [$angus], $this->default, self::CRUZA)->reason);
        $this->assertSame(CalfBreedMissingReason::SIRE_WITHOUT_BREED, $this->proposer->propose($angus, [null], $this->default, self::CRUZA)->reason);
        $this->assertSame(CalfBreedMissingReason::NO_SIRE, $this->proposer->propose($angus, [], $this->default, self::CRUZA)->reason);

        $noCruza = $this->proposer->propose($angus, [BreedComposition::ofBreed(self::HEREFORD)], $this->default, null);
        $this->assertNull($noCruza->breedId);
        $this->assertNotNull($noCruza->composition);
        $this->assertSame(CalfBreedMissingReason::NO_CROSSBRED_BREED, $noCruza->reason);
    }

    public function test_twenty_generations_still_add_up_to_whole(): void
    {
        $angus = BreedComposition::ofBreed(self::ANGUS);
        $dam = BreedComposition::ofBreed(self::HEREFORD);
        for ($generation = 1; $generation <= 20; $generation++) {
            $dam = BreedComposition::offspringOf($angus, $dam);
            $this->assertSame(BreedComposition::WHOLE, array_sum($dam->shares()), "generation {$generation}");
        }
        $this->assertTrue($dam->isWholly(self::ANGUS));
    }

    public function test_only_the_four_thresholds_are_allowed(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new BreedPurityThreshold(58982);
    }

    public function test_shares_must_add_up_to_whole(): void
    {
        $this->expectException(InvalidArgumentException::class);
        BreedComposition::fromShares([self::ANGUS => 32768, self::HEREFORD => 16384]);
    }

    public function test_display_order_largest_first_then_sire_then_sin_detalle_last(): void
    {
        $f1 = BreedComposition::fromShares([self::ANGUS => 32768, self::HEREFORD => 32768]);
        $byHerefordSire = $f1->ordered(BreedComposition::ofBreed(self::HEREFORD));
        $this->assertSame([self::HEREFORD, self::ANGUS], array_column($byHerefordSire, 'breed_id'));

        $withUnknown = BreedComposition::fromShares([BreedComposition::UNKNOWN => 49152, self::ANGUS => 16384]);
        $this->assertSame([self::ANGUS, null], array_column($withUnknown->ordered(), 'breed_id'));

        $threeQuarters = BreedComposition::fromShares([self::ANGUS => 49152, self::HEREFORD => 16384]);
        $this->assertSame([self::ANGUS, self::HEREFORD], array_column($threeQuarters->ordered(), 'breed_id'));
    }

    public function test_percent_and_fraction(): void
    {
        $this->assertSame(75.0, BreedComposition::percent(49152));
        $this->assertSame(93.75, BreedComposition::percent(61440));
        $this->assertSame('3/4', BreedComposition::fraction(49152));
        $this->assertSame('15/16', BreedComposition::fraction(61440));
        $this->assertSame('1', BreedComposition::fraction(65536));
        $this->assertSame(96.875, (new BreedPurityThreshold(BreedPurityThreshold::THIRTY_ONE_THIRTY_SECONDS))->percent());
    }
}

<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Core\Enums\AnimalSex;
use App\Core\Enums\DehorningMethod;
use App\Core\Enums\DehorningStatus;
use App\Core\Services\DehorningPolicy;
use App\Core\ValueObjects\DehorningRecord;
use PHPUnit\Framework\TestCase;

final class DehorningPolicyTest extends TestCase
{
    private DehorningPolicy $policy;

    protected function setUp(): void
    {
        parent::setUp();
        $this->policy = new DehorningPolicy();
    }

    public function test_status_for_female_returns_null(): void
    {
        $this->assertNull($this->policy->status(AnimalSex::FEMALE, false));
        $this->assertNull($this->policy->status(AnimalSex::FEMALE, true));
    }

    public function test_status_for_male_depends_on_active_dehorning(): void
    {
        $this->assertSame(DehorningStatus::NOT_RECORDED, $this->policy->status(AnimalSex::MALE, false));
        $this->assertSame(DehorningStatus::DEHORNED, $this->policy->status(AnimalSex::MALE, true));
    }

    public function test_refusal_for_female(): void
    {
        $this->assertSame('sólo se descornan machos', $this->policy->refusal(AnimalSex::FEMALE, 'TERNERO', null));
    }

    public function test_refusal_for_unassigned_category(): void
    {
        $this->assertSame('asigná la categoría primero', $this->policy->refusal(AnimalSex::MALE, null, null));
        $this->assertSame('asigná la categoría primero', $this->policy->refusal(AnimalSex::MALE, '  ', null));
    }

    public function test_refusal_for_non_male_category(): void
    {
        $this->assertSame(
            'sólo se descornan machos de categoría TERNERO, NOVILLITO, NOVILLO, TORITO o TORO',
            $this->policy->refusal(AnimalSex::MALE, 'VACA', null)
        );
    }

    public function test_refusal_for_already_dehorned(): void
    {
        $active = new DehorningRecord(1, '2026-10-12', DehorningMethod::HOT_IRON);
        $this->assertSame('ya está descornado desde 12/10/2026', $this->policy->refusal(AnimalSex::MALE, 'NOVILLO', $active));
    }

    public function test_refusal_allows_every_male_life_stage(): void
    {
        foreach (['TERNERO', 'ternero', 'NOVILLITO', 'NOVILLO', 'TORITO', 'TORO'] as $code) {
            $this->assertNull($this->policy->refusal(AnimalSex::MALE, $code, null), "Category {$code} should be eligible");
        }
    }
}

<?php

declare(strict_types=1);

namespace Tests\Unit\Assistant;

use App\Application\Services\Assistant\AssistantBlockSummarizer;
use PHPUnit\Framework\TestCase;

/** What the next turn knows of a map already shown: its title and the paddocks it was about. */
class PaddockMapSummaryTest extends TestCase
{
    /** @param list<int>|null $highlighted */
    private function summary(?array $highlighted): string
    {
        return (new AssistantBlockSummarizer())->summarize([[
            'type' => 'paddock_map',
            'title' => 'Toros en servicio',
            'highlighted_ids' => $highlighted,
            'paddocks' => [['id' => 1, 'name' => 'Potrero Sur'], ['id' => 2, 'name' => 'Potrero Norte']],
        ]]);
    }

    public function test_it_names_every_paddock_when_none_is_highlighted(): void
    {
        $this->assertSame('Mapa de potreros: Toros en servicio — Potrero Sur, Potrero Norte', $this->summary(null));
    }

    public function test_it_names_only_the_highlighted_paddocks(): void
    {
        $this->assertSame('Mapa de potreros: Toros en servicio — Potrero Norte', $this->summary([2]));
    }
}

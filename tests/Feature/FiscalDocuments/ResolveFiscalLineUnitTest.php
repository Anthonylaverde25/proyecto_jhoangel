<?php

declare(strict_types=1);

namespace Tests\Feature\FiscalDocuments;

use App\Application\DTOs\PaperUnitResolution as R;
use App\Application\DTOs\ResolvedFiscalLine;
use App\Application\UseCases\FiscalDocuments\ResolveFiscalLinesUseCase;
use App\Core\Interfaces\IFiscalItemMatcher;
use App\Core\ValueObjects\FiscalLineRead;
use App\Core\ValueObjects\PaperUnit;
use Illuminate\Support\Str;
use Tests\Feature\Stock\StockTestCase;

/**
 * The unit of a line read from a provider document (Delivery I, H1): what is written as a unit sets
 * it, what only the description says is suggested, and with nothing on the paper the item's own unit
 * is never assumed unless it is its only option (AGENTS.md §5.D). Lines are named as the item, so
 * they resolve EXACT without the matcher.
 */
class ResolveFiscalLineUnitTest extends StockTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(IFiscalItemMatcher::class, new class implements IFiscalItemMatcher {
            public function match(array $lines, array $catalog, array $providerItemIds, int $companyId): array
            {
                return [];
            }
        });
    }

    public function test_a_printed_unit_of_the_same_dimension_is_set(): void
    {
        $name = $this->item('TN');

        $unit = $this->unitOf($name, new PaperUnit(printedText: 'kg', printedCode: 'KG'));

        $this->assertSame([R::MATCHED, R::BASIS_PRINTED, R::KIND_UNIT, $this->unitId('KG')], [$unit->status, $unit->basis, $unit->kind, $unit->id]);
    }

    public function test_a_printed_unit_of_another_dimension_is_not_set(): void
    {
        $name = $this->item('UNIT');

        $unit = $this->unitOf($name, new PaperUnit(printedText: 'kg', printedCode: 'KG'));

        $this->assertSame([R::NO_MATCH, R::REASON_INCOMPATIBLE_UNIT, null], [$unit->status, $unit->reason, $unit->id]);
    }

    public function test_the_content_picks_the_presentation_of_the_printed_container(): void
    {
        [$name, $p500, $p1000] = $this->bottles();

        $small = $this->unitOf($name, new PaperUnit(printedText: 'frascos', printedContainer: 'FRASCO', contentQuantity: 500, contentCode: 'ML'));
        $big = $this->unitOf($name, new PaperUnit(printedText: 'frascos', printedContainer: 'FRASCO', contentQuantity: 1, contentCode: 'L'));

        $this->assertSame([R::MATCHED, R::KIND_PRESENTATION, $p500], [$small->status, $small->kind, $small->id]);
        $this->assertSame([R::MATCHED, $p1000], [$big->status, $big->id]);
    }

    public function test_a_container_without_content_and_several_presentations_is_ambiguous(): void
    {
        [$name, $p500, $p1000] = $this->bottles();

        $unit = $this->unitOf($name, new PaperUnit(printedText: 'frascos', printedContainer: 'FRASCO'));

        $this->assertSame([R::AMBIGUOUS, null, [$p500, $p1000]], [$unit->status, $unit->id, $unit->candidates]);
    }

    public function test_a_content_no_presentation_holds_names_the_candidates(): void
    {
        [$name, $p500, $p1000] = $this->bottles();

        $unit = $this->unitOf($name, new PaperUnit(printedText: 'frascos', printedContainer: 'FRASCO', contentQuantity: 250, contentCode: 'ML'));

        $this->assertSame([R::NO_MATCH, R::REASON_CONTENT_MISMATCH, [$p500, $p1000]], [$unit->status, $unit->reason, $unit->candidates]);
    }

    public function test_a_container_the_item_does_not_have_is_not_set(): void
    {
        [$name] = $this->bottles();

        $unit = $this->unitOf($name, new PaperUnit(printedText: 'cajas', printedContainer: 'CAJA'));

        $this->assertSame([R::NO_MATCH, R::REASON_NO_PRESENTATION], [$unit->status, $unit->reason]);
    }

    public function test_the_description_only_suggests(): void
    {
        [$name, , $p1000] = $this->bottles();

        $unit = $this->unitOf($name, new PaperUnit(describedText: 'Frascos', describedContainer: 'FRASCO', contentQuantity: 1000, contentCode: 'ML'));

        $this->assertSame([R::SUGGESTED, R::BASIS_DESCRIBED, $p1000], [$unit->status, $unit->basis, $unit->id]);
    }

    public function test_a_content_without_its_unit_only_suggests_even_when_printed(): void
    {
        [$name, , $p1000] = $this->bottles();

        $unit = $this->unitOf($name, new PaperUnit(printedText: 'frascos', printedContainer: 'FRASCO', contentQuantity: 1000));

        $this->assertSame([R::SUGGESTED, $p1000], [$unit->status, $unit->id]);
    }

    public function test_nothing_on_the_paper_never_assumes_the_items_unit(): void
    {
        $name = $this->item('TN');

        $unit = $this->unitOf($name, null);

        $this->assertSame([R::NOT_PRINTED, null], [$unit->status, $unit->id]);
    }

    public function test_nothing_on_the_paper_sets_the_only_option(): void
    {
        $name = $this->item('UNIT');

        $unit = $this->unitOf($name, null);

        $this->assertSame([R::SINGLE_OPTION, R::KIND_UNIT, $this->unitId('UNIT')], [$unit->status, $unit->kind, $unit->id]);
    }

    public function test_an_unknown_word_on_a_service_is_its_only_option(): void
    {
        $name = 'Flete ' . Str::random(6);
        $this->serviceItem($name);

        $unit = $this->unitOf($name, new PaperUnit(printedText: 'viaje'));

        $this->assertSame([R::SINGLE_OPTION, $this->unitId('SERVICE')], [$unit->status, $unit->id]);
    }

    public function test_a_generic_unit_on_a_service_is_one_of_it(): void
    {
        $name = 'Descuento ' . Str::random(6);
        $this->serviceItem($name);

        $unit = $this->unitOf($name, new PaperUnit(printedText: 'u.', printedCode: 'UNIT'));

        $this->assertSame([R::MATCHED, R::BASIS_PRINTED, $this->unitId('SERVICE')], [$unit->status, $unit->basis, $unit->id]);
    }

    public function test_a_generic_unit_on_an_item_counted_otherwise_is_not_set(): void
    {
        $name = $this->item('DOSE');

        $unit = $this->unitOf($name, new PaperUnit(printedText: 'u.', printedCode: 'UNIT'));

        $this->assertSame([R::NO_MATCH, R::REASON_INCOMPATIBLE_UNIT], [$unit->status, $unit->reason]);
    }

    public function test_an_unknown_word_on_an_item_with_options_is_not_set(): void
    {
        $name = $this->item('TN');

        $unit = $this->unitOf($name, new PaperUnit(printedText: 'camión'));

        $this->assertSame([R::NO_MATCH, R::REASON_UNKNOWN_UNIT], [$unit->status, $unit->reason]);
    }

    public function test_a_described_container_the_item_does_not_use_falls_back_to_its_only_option(): void
    {
        $name = $this->item('UNIT');

        $unit = $this->unitOf($name, new PaperUnit(describedText: 'Fardos', describedContainer: 'FARDO'));

        $this->assertSame(R::SINGLE_OPTION, $unit->status);
    }

    public function test_a_line_without_item_has_no_unit(): void
    {
        [$line] = app(ResolveFiscalLinesUseCase::class)(
            [new FiscalLineRead(1, 'Nada parecido ' . Str::random(6), paperUnit: new PaperUnit(printedText: 'kg', printedCode: 'KG'))],
            null,
            $this->company->id,
        );

        $this->assertNull($line->unit);
    }

    public function test_the_agent_shape_is_read(): void
    {
        $line = FiscalLineRead::fromAgentLine([
            'description' => 'Rollos alambre x 1000',
            'paper_unit' => ['printed' => null, 'described' => ['text' => 'Rollos', 'container' => 'ROLLO'], 'content' => ['quantity' => 1000.0, 'code' => null]],
        ], 1);

        $this->assertSame(['Rollos', 'ROLLO', 1000.0, null], [
            $line->paperUnit?->describedText, $line->paperUnit?->describedContainer, $line->paperUnit?->contentQuantity, $line->paperUnit?->contentCode,
        ]);
        $this->assertNull(FiscalLineRead::fromAgentLine(['description' => 'Avena', 'paper_unit' => null], 1)->paperUnit);
    }

    private function item(string $unit): string
    {
        $name = 'Insumo ' . $unit . ' ' . Str::random(6);
        $this->createItem(['name' => $name, 'unit_of_measure_id' => $this->unitId($unit)]);

        return $name;
    }

    /** @return array{0: string, 1: int, 2: int} an item in ml with "Frasco × 500 ml" and "Frasco × 1.000 ml". */
    private function bottles(): array
    {
        $name = 'Ivermectina ' . Str::random(6);
        [$itemId, $p500] = $this->stockedItem($name, 'ML', 'Frasco × 500 ml', '500');
        $p1000 = (int) $this->apiAs('POST', "/items/{$itemId}/presentations", ['name' => 'Frasco × 1.000 ml', 'factor_to_item_unit' => '1000'])
            ->assertStatus(201)->json('id');

        return [$name, $p500, $p1000];
    }

    private function unitOf(string $name, ?PaperUnit $paper): R
    {
        /** @var ResolvedFiscalLine $line */
        [$line] = app(ResolveFiscalLinesUseCase::class)([new FiscalLineRead(1, $name, paperUnit: $paper)], null, $this->company->id);
        $this->assertNotNull($line->itemId, 'The line resolves EXACT by name.');
        $this->assertNotNull($line->unit);

        return $line->unit;
    }
}

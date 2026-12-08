<?php

declare(strict_types=1);

namespace App\Application\Services\FiscalDocuments;

use App\Application\DTOs\PaperUnitResolution as R;
use App\Core\ValueObjects\CatalogUnit;
use App\Core\ValueObjects\ItemInputChoices;
use App\Core\ValueObjects\ItemNameText;
use App\Core\ValueObjects\PaperUnit;

/**
 * The unit or presentation a read line is loaded in (Delivery I, H1). The paper decides: the unit
 * written as a unit sets it; the description's opening word or a content without unit only suggests
 * it; with nothing on the paper, only an item with a single option gets one. The item's own unit is
 * never assumed (AGENTS.md §5.D).
 */
final class PaperUnitResolver
{
    /** "u.", "unidad", "unid." on the paper (app/services/fiscal/paper_unit.py). */
    private const GENERIC_UNIT = 'UNIT';

    private const SERVICE_UNIT = 'SERVICE';

    /** Tolerance when a content is compared with a presentation's factor (4 decimals). */
    private const EPSILON = 0.00005;

    /**
     * @param array<string, CatalogUnit> $units the company's active units, by code
     */
    public function resolve(?PaperUnit $paper, ItemInputChoices $item, array $units): R
    {
        $single = $this->singleOption($item, $units);

        if ($paper?->printedText !== null) {
            $found = $this->byWord($paper->printedCode, $paper->printedContainer, $paper, $item, $units, R::BASIS_PRINTED);

            if ($found === null) {
                // A word that is neither unit nor container ("viaje", "horas").
                return $single ?? new R(R::NO_MATCH, R::BASIS_PRINTED, reason: R::REASON_UNKNOWN_UNIT);
            }

            return $found;
        }

        if ($paper?->describedContainer !== null) {
            $found = $this->byWord(null, $paper->describedContainer, $paper, $item, $units, R::BASIS_DESCRIBED);

            if ($found !== null && $found->status === R::MATCHED) {
                return $found->withStatus(R::SUGGESTED, R::BASIS_DESCRIBED);
            }

            // "Fardos de alfalfa" on an item counted in units: the hint has nothing to add.
            return $single ?? $found ?? new R(R::NOT_PRINTED, R::BASIS_NONE);
        }

        return $single ?? new R(R::NOT_PRINTED, R::BASIS_NONE);
    }

    /**
     * @param array<string, CatalogUnit> $units
     */
    private function byWord(?string $code, ?string $container, PaperUnit $paper, ItemInputChoices $item, array $units, string $basis): ?R
    {
        if ($code !== null) {
            return $this->byUnit($code, $item, $units, $basis);
        }

        if ($container !== null) {
            return $this->byContainer($container, $paper, $item, $units, $basis);
        }

        return null;
    }

    /**
     * @param array<string, CatalogUnit> $units
     */
    private function byUnit(string $code, ItemInputChoices $item, array $units, string $basis): R
    {
        $unit = $units[$code] ?? null;

        if ($unit !== null && $item->unit !== null && ($unit->id === $item->unit->id || $unit->convertsWith($item->unit))) {
            return new R(R::MATCHED, $basis, R::KIND_UNIT, $unit->id);
        }

        // H2-F2: "1 u." on a service or a concept (a discount, a freight) is one of it. Only for services:
        // "10 u." of a vaccine counted in doses may be bottles, so it keeps asking.
        if ($code === self::GENERIC_UNIT && $item->unit?->code === self::SERVICE_UNIT && $item->presentations === []) {
            return new R(R::MATCHED, $basis, R::KIND_UNIT, $item->unit->id);
        }

        return new R(R::NO_MATCH, $basis, reason: R::REASON_INCOMPATIBLE_UNIT);
    }

    /**
     * @param array<string, CatalogUnit> $units
     */
    private function byContainer(string $container, PaperUnit $paper, ItemInputChoices $item, array $units, string $basis): R
    {
        $candidates = array_values(array_filter(
            $item->presentations,
            fn (array $p) => $this->containerOf($p['name']) === $container,
        ));
        $ids = array_map(fn (array $p) => $p['id'], $candidates);

        if ($candidates === []) {
            return new R(R::NO_MATCH, $basis, reason: R::REASON_NO_PRESENTATION);
        }

        $content = $this->contentInItemUnit($paper, $item, $units);

        if ($content === null) {
            return count($candidates) === 1
                ? new R(R::MATCHED, $basis, R::KIND_PRESENTATION, $candidates[0]['id'])
                : new R(R::AMBIGUOUS, $basis, candidates: $ids);
        }

        [$quantity, $written] = $content;
        $matches = array_values(array_filter(
            $candidates,
            fn (array $p) => abs((float) $p['factor'] - $quantity) < self::EPSILON * max(1.0, $quantity),
        ));

        if (count($matches) !== 1) {
            return count($matches) === 0
                ? new R(R::NO_MATCH, $basis, reason: R::REASON_CONTENT_MISMATCH, candidates: $ids)
                : new R(R::AMBIGUOUS, $basis, candidates: $ids);
        }

        // "x 1000" without its unit decides by the number alone: the user confirms it.
        return new R($written ? R::MATCHED : R::SUGGESTED, $basis, R::KIND_PRESENTATION, $matches[0]['id']);
    }

    /**
     * What one container holds in the item's unit, and whether the paper wrote its unit; null when
     * there is no content or it cannot be compared (another dimension).
     *
     * @param array<string, CatalogUnit> $units
     * @return array{0: float, 1: bool}|null
     */
    private function contentInItemUnit(PaperUnit $paper, ItemInputChoices $item, array $units): ?array
    {
        if ($paper->contentQuantity === null) {
            return null;
        }

        if ($paper->contentCode === null) {
            return [$paper->contentQuantity, false];
        }

        $unit = $units[$paper->contentCode] ?? null;

        if ($unit === null || $item->unit === null) {
            return null;
        }

        if ($unit->id === $item->unit->id) {
            return [$paper->contentQuantity, true];
        }

        if (!$unit->convertsWith($item->unit)) {
            return null;
        }

        return [$paper->contentQuantity * (float) $unit->factorToBase / (float) $item->unit->factorToBase, true];
    }

    /**
     * The only option an item admits: no presentations and no other unit it converts with.
     *
     * @param array<string, CatalogUnit> $units
     */
    private function singleOption(ItemInputChoices $item, array $units): ?R
    {
        $unit = $item->unit;

        if ($unit === null || $item->presentations !== []) {
            return null;
        }

        foreach ($units as $other) {
            if ($other->id !== $unit->id && $other->convertsWith($unit)) {
                return null;
            }
        }

        return new R(R::SINGLE_OPTION, R::BASIS_NONE, R::KIND_UNIT, $unit->id);
    }

    /** "Frasco × 500 ml" → FRASCO; "Bidón × 20 l" → BIDON; "Bolsas × 25 kg" → BOLSA. */
    private function containerOf(string $name): string
    {
        $folded = ItemNameText::of($name)->value;
        $word = strtoupper(explode(' ', $folded)[0]);

        foreach (['', 'ES', 'S'] as $suffix) {
            $stem = $suffix === '' ? $word : (str_ends_with($word, $suffix) ? substr($word, 0, -strlen($suffix)) : null);
            if ($stem !== null && in_array($stem, self::CONTAINERS, true)) {
                return $stem;
            }
        }

        return $word;
    }

    /** The containers the agent names (app/services/fiscal/paper_unit.py). */
    private const CONTAINERS = ['FRASCO', 'BOLSA', 'TAMBOR', 'BIDON', 'ROLLO', 'CAJA', 'BULTO', 'BALDE', 'PACK', 'AMPOLLA', 'FARDO'];
}

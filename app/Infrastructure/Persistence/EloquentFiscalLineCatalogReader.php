<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Core\Interfaces\IFiscalLineCatalogReader;
use App\Core\ValueObjects\CatalogUnit;
use App\Core\ValueObjects\FiscalCatalogItem;
use App\Core\ValueObjects\ItemInputChoices;
use Illuminate\Support\Facades\DB;

class EloquentFiscalLineCatalogReader implements IFiscalLineCatalogReader
{
    public function activeItems(int $companyId): array
    {
        $items = DB::table('items')
            ->leftJoin('units_of_measure', 'units_of_measure.id', '=', 'items.unit_of_measure_id')
            ->leftJoin('item_categories', 'item_categories.id', '=', 'items.item_category_id')
            ->where('items.company_id', $companyId)
            ->where('items.is_active', true)
            ->orderBy('items.id')
            ->get(['items.id', 'items.name', 'items.type', 'items.description', 'units_of_measure.symbol as unit', 'item_categories.name as category']);

        $presentations = DB::table('item_presentations')
            ->whereIn('item_id', $items->pluck('id'))
            ->where('is_active', true)
            ->orderBy('id')
            ->get(['item_id', 'name'])
            ->groupBy('item_id');

        return $items->map(fn (object $row) => new FiscalCatalogItem(
            (int) $row->id,
            (string) $row->name,
            (string) $row->type,
            $row->unit !== null ? (string) $row->unit : null,
            $row->category !== null ? (string) $row->category : null,
            $row->description !== null ? mb_substr((string) $row->description, 0, 160) : null,
            ($presentations[$row->id] ?? collect())->pluck('name')->map(fn ($n) => (string) $n)->values()->all(),
        ))->values()->all();
    }

    public function itemIdsOfProvider(int $providerId, int $companyId): array
    {
        return DB::table('item_provider')
            ->where('company_id', $companyId)
            ->where('provider_id', $providerId)
            ->pluck('item_id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();
    }

    public function inputChoices(array $itemIds, int $companyId): array
    {
        if ($itemIds === []) {
            return [];
        }

        $items = DB::table('items')
            ->leftJoin('units_of_measure', 'units_of_measure.id', '=', 'items.unit_of_measure_id')
            ->where('items.company_id', $companyId)
            ->whereIn('items.id', $itemIds)
            ->get(['items.id', 'units_of_measure.id as unit_id', 'units_of_measure.code', 'units_of_measure.dimension', 'units_of_measure.factor_to_base']);

        $presentations = DB::table('item_presentations')
            ->whereIn('item_id', $items->pluck('id'))
            ->where('is_active', true)
            ->orderBy('id')
            ->get(['id', 'item_id', 'name', 'factor_to_item_unit'])
            ->groupBy('item_id');

        $choices = [];
        foreach ($items as $row) {
            $choices[(int) $row->id] = new ItemInputChoices(
                (int) $row->id,
                $row->unit_id !== null ? $this->unit($row->unit_id, $row->code, $row->dimension, $row->factor_to_base) : null,
                ($presentations[$row->id] ?? collect())->map(fn (object $p) => [
                    'id' => (int) $p->id,
                    'name' => (string) $p->name,
                    'factor' => (string) $p->factor_to_item_unit,
                ])->values()->all(),
            );
        }

        return $choices;
    }

    public function units(int $companyId): array
    {
        $units = [];
        foreach (DB::table('units_of_measure')->where('company_id', $companyId)->where('is_active', true)
            ->get(['id', 'code', 'dimension', 'factor_to_base']) as $row) {
            $units[(string) $row->code] = $this->unit($row->id, $row->code, $row->dimension, $row->factor_to_base);
        }

        return $units;
    }

    private function unit(mixed $id, mixed $code, mixed $dimension, mixed $factor): CatalogUnit
    {
        return new CatalogUnit((int) $id, (string) $code, (string) $dimension, $factor !== null ? (string) $factor : null);
    }

    public function vatRateIdsByCode(): array
    {
        return DB::table('tax_rates')
            ->join('taxes', 'taxes.id', '=', 'tax_rates.tax_id')
            ->where('taxes.kind', 'VAT')
            ->whereNull('tax_rates.valid_to')
            ->pluck('tax_rates.id', 'tax_rates.code')
            ->map(fn ($id) => (int) $id)
            ->all();
    }
}

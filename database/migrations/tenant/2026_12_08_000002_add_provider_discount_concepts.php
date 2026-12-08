<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Delivery J (H2): gives every company the "Bonificaciones y descuentos" system category and its two
 * concepts, so a credit note that names no article keeps its credit on the paper without moving stock.
 * The data is frozen here on purpose (BaseItemCatalog may change later). A concept the company
 * already has, by code or by name, is left as it is.
 */
return new class extends Migration
{
    private const CATEGORY = ['code' => 'PROVIDER_DISCOUNTS', 'name' => 'Bonificaciones y descuentos', 'order' => 14];

    /** @var list<array{code:string,name:string,description:string}> */
    private const ITEMS = [
        ['code' => 'BONIF-COM', 'name' => 'Bonificación comercial de proveedor',
            'description' => 'Bonificación por volumen o acuerdo comercial que no nombra un artículo. No mueve stock.'],
        ['code' => 'DTO-PP', 'name' => 'Descuento por pronto pago',
            'description' => 'Descuento financiero por pagar antes o al contado. No baja el costo de la mercadería.'],
    ];

    public function up(): void
    {
        $now = now();
        foreach (DB::table('companies')->pluck('id') as $companyId) {
            $companyId = (int) $companyId;
            $categoryId = DB::table('item_categories')->where('company_id', $companyId)->where('code', self::CATEGORY['code'])->value('id')
                ?? DB::table('item_categories')->insertGetId([
                    'company_id' => $companyId, 'parent_id' => null, 'code' => self::CATEGORY['code'], 'name' => self::CATEGORY['name'],
                    'is_active' => true, 'display_order' => self::CATEGORY['order'], 'is_system' => true,
                    'created_at' => $now, 'updated_at' => $now,
                ]);
            $unitId = DB::table('units_of_measure')->where('company_id', $companyId)->where('code', 'SERVICE')->value('id');
            if ($unitId === null) {
                continue;
            }

            foreach (self::ITEMS as $item) {
                $exists = DB::table('items')->where('company_id', $companyId)
                    ->where(fn ($q) => $q->where('code', $item['code'])->orWhere('name', $item['name']))
                    ->exists();
                if ($exists) {
                    continue;
                }
                DB::table('items')->insert([
                    'company_id' => $companyId, 'item_category_id' => $categoryId, 'unit_of_measure_id' => $unitId,
                    'code' => $item['code'], 'name' => $item['name'], 'description' => $item['description'],
                    'type' => 'SERVICE', 'track_stock' => false, 'is_active' => true,
                    'created_at' => $now, 'updated_at' => $now,
                ]);
            }
        }
    }

    public function down(): void
    {
        // Concepts already used on a document stay: deleting them would orphan the paper.
        $used = DB::table('fiscal_document_lines')->pluck('item_id')->all();
        DB::table('items')->whereIn('code', array_column(self::ITEMS, 'code'))->whereNotIn('id', $used)->delete();
        DB::table('item_categories')->where('code', self::CATEGORY['code'])
            ->whereNotIn('id', DB::table('items')->whereNotNull('item_category_id')->pluck('item_category_id'))
            ->delete();
    }
};

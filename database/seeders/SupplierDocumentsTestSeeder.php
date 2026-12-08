<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Core\Enums\PartnerRole;
use App\Models\Company;
use App\Models\Item;
use App\Models\ItemCategory;
use App\Models\ItemPresentation;
use App\Models\ItemProvider;
use App\Models\Partner;
use App\Models\UnitOfMeasure;
use Database\Seeders\Concerns\SeedsPartners;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Providers and items behind the sample provider documents in
 * docs/documentacion_arca/documentos_ejemplos (invoices A and B, credit notes and delivery notes).
 *
 * The catalog is built so that the paper and the item disagree on purpose: oats stored in tonnes
 * but invoiced in kg or quintals, corn stored in quintals, soybean meal stored in kg but invoiced in
 * tonnes, articles bought by presentation (bags, bottles, drums, wire rolls). The first company
 * (Hacienda Principal, Responsable Inscripto) gets the whole battery; the second one (Hacienda
 * Secundaria, invoiced as Monotributo) only what its letter B documents need.
 *
 * Items are identified by name (codes are assigned in sequence, as the screen would), so re-seeding
 * creates only what is missing and never touches what the flow already changed. Runs after
 * StockLedgerTestSeeder: it reuses its fuel provider and Gasoil.
 */
class SupplierDocumentsTestSeeder extends Seeder
{
    use SeedsPartners;

    public const ACOPIO_DON_PEDRO = '30719100011';
    public const FORRAJES_DEL_OESTE = '30719100046';
    public const NUTRIPAMPA = '30719100038';
    public const VETERINARIA_SAN_ROQUE = '30719100054';
    public const CORRALON_EL_MOLINO = '30719100062';
    public const SEMILLERA_LA_ESPERANZA = '30719100070';
    public const TRANSPORTES_FERREYRA = '30719100089';
    /** Seeded by StockLedgerTestSeeder (Estación de Servicio La Ruta). */
    public const FUEL_PROVIDER = '30715554441';

    private int $companyId;

    public function run(): void
    {
        $companies = Company::query()->orderBy('id')->limit(2)->pluck('id')->map(fn ($id) => (int) $id)->all();
        if ($companies === []) {
            $this->command?->warn('SupplierDocumentsTestSeeder: no hay compañía cargada. Se omite.');

            return;
        }

        DB::transaction(function () use ($companies): void {
            $this->companyId = $companies[0];
            $this->seedMainCompany();

            if (isset($companies[1])) {
                $this->companyId = $companies[1];
                $this->seedSecondaryCompany();
            }
        });
    }

    private function seedMainCompany(): void
    {
        $acopio = $this->provider(self::ACOPIO_DON_PEDRO, 'Acopio Don Pedro S.A.', 'Acopio Don Pedro',
            'Ruta Nacional 5 Km 162, Chivilcoy', ['Pedro Larrañaga', '(02346) 42-7710']);
        $forrajes = $this->forrajesDelOeste();
        $nutripampa = $this->nutriPampa();
        $sanRoque = $this->veterinariaSanRoque();
        $molino = $this->provider(self::CORRALON_EL_MOLINO, 'Corralón El Molino S.A.', 'Corralón El Molino',
            '9 de Julio 1100, Chivilcoy', ['Mostrador', '(02346) 43-0099']);
        $semillera = $this->provider(self::SEMILLERA_LA_ESPERANZA, 'Semillera La Esperanza S.A.', 'Semillera La Esperanza',
            'Ruta Provincial 46 Km 4, Bragado', ['Martín Ochoa', '(02342) 41-5522']);
        $ferreyra = $this->provider(self::TRANSPORTES_FERREYRA, 'Transportes Hnos. Ferreyra S.R.L.', 'Transportes Ferreyra',
            'Av. Ceballos 2350, Chivilcoy', ['Luis Ferreyra', '(02346) 15-512233']);

        $quintal = $this->quintal();
        $grains = $this->category('GRAINS', 'Granos', 'FEED', 1);
        $concentrates = $this->category('PROTEIN_CONCENTRATES', 'Concentrados proteicos', 'FEED', 2);
        $forages = $this->category('FORAGES', 'Forrajes', 'FEED', 3);
        $minerals = $this->category('MINERALS', 'Sales minerales', 'NUTRITION', 1);
        $supplements = $this->category('ENERGY_SUPPLEMENTS', 'Suplementos energéticos', 'NUTRITION', 2);
        $endectocides = $this->category('ENDECTOCIDES', 'Endectocidas', 'HEALTH', 1);
        $vaccines = $this->category('VACCINES', 'Vacunas', 'HEALTH', 2);
        $fencing = $this->category('FENCING', 'Alambrados', 'MAINTENANCE', 1);

        // Bulk only, no presentation on purpose: the papers count it in kg or quintals, never in TN,
        // so a read line must take the printed unit and never assume the item's (Delivery I).
        $oats = $this->article('Avena grano', 'TN', $grains, 'Avena para suplementar. Se guarda en toneladas; el acopio factura en kg o en quintales.');
        $this->link($oats, $acopio, 2, true);
        $this->link($oats, $semillera, 5, false);

        $corn = $this->article('Maíz grano entero', $quintal->code, $grains, 'Se guarda en quintales; el acopio factura en kg.');
        $this->presentation($corn, 'Bolsa × 50 kg', '0.5');
        $this->link($corn, $acopio, 2, true);
        $this->link($corn, $semillera, 5, false);

        $soyMeal = $this->article('Expeller de soja', 'KG', $concentrates, 'Se guarda en kg; la fábrica factura en toneladas.');
        $this->presentation($soyMeal, 'Bolsa × 40 kg', '40');
        $this->presentation($soyMeal, 'Big bag × 1.000 kg', '1000');
        $this->link($soyMeal, $nutripampa, 7, true);

        $premix = $this->article('Núcleo vitamínico mineral recría', 'KG', $minerals, null);
        $this->presentation($premix, 'Bolsa × 25 kg', '25');
        $this->link($premix, $nutripampa, 7, true);

        $molasses = $this->article('Melaza de caña', 'KG', $supplements, null);
        $this->presentation($molasses, 'Tambor × 300 kg', '300');
        $this->presentation($molasses, 'Bidón × 25 kg', '25');
        $this->link($molasses, $nutripampa, 10, true);

        $hay = $this->article('Fardo de alfalfa', 'UNIT', $forages, 'Fardo prismático de 25 a 30 kg.');
        $this->link($hay, $forrajes, 3, true);

        $this->veterinaryItems($endectocides, $vaccines, $sanRoque);

        $wire = $this->article('Alambre alta resistencia 17/15', 'M', $fencing, null);
        $this->presentation($wire, 'Rollo × 1.000 m', '1000');
        $this->link($wire, $molino, 1, true);

        $post = $this->article('Poste de quebracho 2,20 m', 'UNIT', $fencing, null);
        $this->link($post, $molino, 1, true);

        $freight = $this->freight();
        $this->link($freight, $ferreyra, null, true);
        $this->link($freight, $forrajes, null, false);

        $gasoil = Item::withoutGlobalScopes()->where('company_id', $this->companyId)->where('code', 'GASOIL')->first();
        $fuelProvider = Partner::withoutGlobalScopes()->where('company_id', $this->companyId)->where('cuit', self::FUEL_PROVIDER)->first();
        if ($gasoil === null || $fuelProvider === null) {
            $this->command?->warn('SupplierDocumentsTestSeeder: falta Gasoil o La Ruta (correr StockLedgerTestSeeder). Se omite la presentación.');
        } else {
            $this->presentation($gasoil, 'Bidón × 20 l', '20');
            $this->link($gasoil, $fuelProvider, 1, true);
        }
    }

    /**
     * Hacienda Secundaria: what its letter B invoices and credit notes need, molasses from two
     * suppliers included (NC10: a price credit over a mixed stock).
     */
    private function seedSecondaryCompany(): void
    {
        $forrajes = $this->forrajesDelOeste();
        $sanRoque = $this->veterinariaSanRoque();
        $nutripampa = $this->nutriPampa();

        $molasses = $this->article('Melaza de caña', 'KG', $this->category('ENERGY_SUPPLEMENTS', 'Suplementos energéticos', 'NUTRITION', 2), null);
        $this->presentation($molasses, 'Bidón × 25 kg', '25');
        $this->presentation($molasses, 'Tambor × 300 kg', '300');
        $this->link($molasses, $forrajes, 3, true);
        $this->link($molasses, $nutripampa, 10, false);

        $hay = $this->article('Fardo de alfalfa', 'UNIT', $this->category('FORAGES', 'Forrajes', 'FEED', 3), 'Fardo prismático de 25 a 30 kg.');
        $this->link($hay, $forrajes, 3, true);

        $this->veterinaryItems(
            $this->category('ENDECTOCIDES', 'Endectocidas', 'HEALTH', 1),
            $this->category('VACCINES', 'Vacunas', 'HEALTH', 2),
            $sanRoque,
        );

        $this->link($this->freight(), $forrajes, null, true);
    }

    private function veterinaryItems(ItemCategory $endectocides, ItemCategory $vaccines, Partner $provider): void
    {
        $ivermectin = $this->article('Ivermectina 3,15% larga acción', 'ML', $endectocides,
            'Endectocida inyectable de larga acción. 1 ml cada 50 kg.');
        $this->presentation($ivermectin, 'Frasco × 500 ml', '500');
        $this->presentation($ivermectin, 'Frasco × 1.000 ml', '1000');
        $this->link($ivermectin, $provider, 2, true);

        $vaccine = $this->article('Vacuna clostridial polivalente', 'DOSE', $vaccines, 'Mancha, gangrena y enterotoxemia. 2 ml por dosis.');
        $this->presentation($vaccine, 'Frasco × 50 dosis', '50');
        $this->presentation($vaccine, 'Frasco × 125 dosis', '125');
        $this->link($vaccine, $provider, 2, true);
    }

    private function nutriPampa(): Partner
    {
        return $this->provider(self::NUTRIPAMPA, 'Nutrición Animal Pampeana S.A.', 'NutriPampa',
            'Parque Industrial Lote 14, Junín', ['Carla Benítez', '(0236) 444-3190']);
    }

    private function forrajesDelOeste(): Partner
    {
        return $this->provider(self::FORRAJES_DEL_OESTE, 'Forrajes del Oeste S.R.L.', 'Forrajes del Oeste',
            'Ruta Provincial 30 Km 12, Chivilcoy', ['Sergio Pereyra', '(02346) 15-660041']);
    }

    private function veterinariaSanRoque(): Partner
    {
        return $this->provider(self::VETERINARIA_SAN_ROQUE, 'Veterinaria San Roque S.R.L.', 'Veterinaria San Roque',
            'Av. Soarez 480, Chivilcoy', ['Dra. Paula Giménez', '(02346) 42-3388']);
    }

    private function freight(): Item
    {
        return $this->item('Flete de insumos', 'SERVICE', 'SERVICE', $this->category('FREIGHT'), 'Flete corto de insumos al campo.');
    }

    /** @param array{0: string, 1: string} $contact */
    private function provider(string $cuit, string $legalName, string $commercialName, string $location, array $contact): Partner
    {
        return $this->seedPartner($this->companyId, $cuit, [
            'name' => $legalName,
            'commercial_name' => $commercialName,
            'location' => $location,
        ], [PartnerRole::SUPPLIER_ITEMS], ['name' => $contact[0], 'phone' => $contact[1]]);
    }

    /** The company unit Quintal (ItemCatalogTestSeeder creates it on the first company). */
    private function quintal(): UnitOfMeasure
    {
        return UnitOfMeasure::withoutGlobalScopes()->firstOrCreate(
            ['company_id' => $this->companyId, 'code' => 'QQ'],
            ['name' => 'Quintal', 'symbol' => 'qq', 'dimension' => 'MASS', 'factor_to_base' => '100',
                'is_base' => false, 'is_active' => true, 'display_order' => 4]
        );
    }

    /** A base category by code, or a subcategory created under the base $parentCode when missing. */
    private function category(string $code, ?string $name = null, ?string $parentCode = null, int $order = 1): ItemCategory
    {
        $existing = ItemCategory::withoutGlobalScopes()->where('company_id', $this->companyId)->where('code', $code)->first();
        if ($existing !== null) {
            return $existing;
        }
        if ($name === null || $parentCode === null) {
            throw new \RuntimeException("Base category {$code} missing: run CompanyItemCatalogSeeder first.");
        }

        return ItemCategory::withoutGlobalScopes()->create([
            'company_id' => $this->companyId,
            'parent_id' => $this->category($parentCode)->id,
            'code' => $code,
            'name' => $name,
            'is_active' => true,
            'display_order' => $order,
        ]);
    }

    private function article(string $name, string $unitCode, ItemCategory $category, ?string $description): Item
    {
        return $this->item($name, 'ARTICLE', $unitCode, $category, $description);
    }

    private function item(string $name, string $type, string $unitCode, ItemCategory $category, ?string $description): Item
    {
        $existing = Item::withoutGlobalScopes()->where('company_id', $this->companyId)->where('name', $name)->first();
        if ($existing !== null) {
            return $existing;
        }

        $unitId = UnitOfMeasure::withoutGlobalScopes()->where('company_id', $this->companyId)->where('code', $unitCode)->value('id')
            ?? throw new \RuntimeException("Unit {$unitCode} missing: run CompanyItemCatalogSeeder first.");

        return Item::withoutGlobalScopes()->create([
            'company_id' => $this->companyId,
            'code' => $this->nextCode($type === 'SERVICE' ? 'SRV' : 'ART'),
            'name' => $name,
            'description' => $description,
            'type' => $type,
            'track_stock' => $type === 'ARTICLE',
            'unit_of_measure_id' => $unitId,
            'item_category_id' => $category->id,
            'is_active' => true,
        ]);
    }

    /** The company's next ART-/SRV- code, as the screen assigns it. */
    private function nextCode(string $prefix): string
    {
        $max = Item::withoutGlobalScopes()
            ->where('company_id', $this->companyId)
            ->where('code', 'like', "{$prefix}-%")
            ->pluck('code')
            ->map(fn (string $code) => (int) substr($code, strlen($prefix) + 1))
            ->max() ?? 0;

        return sprintf('%s-%04d', $prefix, $max + 1);
    }

    private function presentation(Item $item, string $name, string $factor): void
    {
        ItemPresentation::query()->firstOrCreate(
            ['item_id' => $item->id, 'name' => $name],
            ['factor_to_item_unit' => $factor, 'is_active' => true]
        );
    }

    private function link(Item $item, Partner $provider, ?int $leadTimeDays, bool $preferred): void
    {
        ItemProvider::withoutGlobalScopes()->firstOrCreate(
            ['company_id' => $this->companyId, 'item_id' => $item->id, 'provider_id' => $provider->id],
            ['lead_time_days' => $leadTimeDays, 'is_preferred' => $preferred]
        );
    }
}

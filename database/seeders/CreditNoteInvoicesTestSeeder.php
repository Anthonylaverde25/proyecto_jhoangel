<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Application\DTOs\Stock\FiscalDocumentDTO;
use App\Application\DTOs\Stock\StockOperationDTO;
use App\Application\UseCases\FiscalDocuments\RegisterFiscalDocumentUseCase;
use App\Application\UseCases\Stock\RegisterConsumptionUseCase;
use App\Core\Interfaces\ICompanyContext;
use App\Models\Company;
use App\Models\FiscalDocumentType;
use App\Models\Item;
use App\Models\ItemPresentation;
use App\Models\Partner;
use App\Models\Tax;
use App\Models\TaxRate;
use App\Models\UnitOfMeasure;
use Illuminate\Database\Seeder;

/**
 * The invoices the delivery J credit notes credit (docs/documentacion_arca/documentos_ejemplos,
 * NC04 to NC06, `notas_credito.py`), registered through the use case so their goods are in stock
 * and a price-only credit has value to lower. They have no paper: reading a note finds them.
 *
 * - Veterinaria San Roque 0003-00004480 (20/11): credited by NC04 (price difference).
 * - NutriPampa 0004-00008640 (12/10) and 0004-00008702 (29/10): the period of NC06 (October).
 * - NutriPampa 0004-00008790 (14/11): credited by NC05 (return + price + prompt payment).
 * - NutriPampa 0004-00008702 also feeds NC07: 290 of its 300 kg of molasses are consumed (25/11), so
 *   the bonus is larger than what is left and part of it stays unabsorbed.
 * - NutriPampa 0004-00008640 is the registered one of the two NC08 prints (0004-00008599 is not).
 * - Hacienda Secundaria: Veterinaria San Roque B 0003-00001350 (18/11), credited by NC09 (letter B);
 *   200 kg of molasses from Forrajes del Oeste (B 0001-00000210, 1.000 / kg) and 200 kg from NutriPampa
 *   (B 0004-00008855, 800 / kg), 300 kg used (28/11): NC10 credits the first one over a mixed stock.
 *
 * Every load carries a fixed idempotency key: seeding again duplicates nothing. Runs after
 * SupplierDocumentsTestSeeder, on the first two companies.
 */
class CreditNoteInvoicesTestSeeder extends Seeder
{
    private int $companyId;

    public function run(): void
    {
        $companies = Company::query()->orderBy('id')->limit(2)->pluck('id')->map(fn ($id) => (int) $id)->all();
        if ($companies === []) {
            $this->command?->warn('CreditNoteInvoicesTestSeeder: no hay compañía cargada. Se omite.');

            return;
        }
        // The use cases read the active company through the Eloquent scope: set it per company and
        // give back whatever was active before (a test, an HTTP request).
        $context = app(ICompanyContext::class);
        $previous = $context->getCompanyId();
        try {
            $this->onCompany($companies[0]);
            $this->seedMainCompany();

            if (isset($companies[1])) {
                $this->onCompany($companies[1]);
                $this->seedSecondaryCompany();
            }
        } finally {
            if ($previous !== null) {
                $context->setCompanyId($previous);
            }
        }
    }

    private function onCompany(int $companyId): void
    {
        $this->companyId = $companyId;
        app(ICompanyContext::class)->setCompanyId($companyId);
    }

    private function seedMainCompany(): void
    {
        $sanRoque = $this->provider(SupplierDocumentsTestSeeder::VETERINARIA_SAN_ROQUE);
        $nutripampa = $this->provider(SupplierDocumentsTestSeeder::NUTRIPAMPA);
        $ivermectin = $this->item('Ivermectina 3,15% larga acción');
        $vaccine = $this->item('Vacuna clostridial polivalente');
        $soyMeal = $this->item('Expeller de soja');
        $premix = $this->item('Núcleo vitamínico mineral recría');
        $molasses = $this->item('Melaza de caña');
        if (!$sanRoque || !$nutripampa || !$ivermectin || !$vaccine || !$soyMeal || !$premix || !$molasses) {
            $this->command?->warn('CreditNoteInvoicesTestSeeder: falta el catálogo de SupplierDocumentsTestSeeder. Se omite.');

            return;
        }

        $this->invoice('seed-j-sr-4480', $sanRoque, 3, 4480, '2026-11-20', [
            $this->line($ivermectin, '4', '44900', 'VAT_21', presentation: 'Frasco × 500 ml'),
            $this->line($vaccine, '2', '52300', 'VAT_21', presentation: 'Frasco × 125 dosis'),
        ]);
        $this->invoice('seed-j-np-8640', $nutripampa, 4, 8640, '2026-10-12', [
            $this->line($soyMeal, '2', '410000', 'VAT_10_5', unit: 'TN'),
            $this->line($premix, '10', '41800', 'VAT_21', presentation: 'Bolsa × 25 kg'),
        ]);
        $this->invoice('seed-j-np-8702', $nutripampa, 4, 8702, '2026-10-29', [
            $this->line($soyMeal, '1.5', '415000', 'VAT_10_5', unit: 'TN'),
            $this->line($molasses, '1', '255000', 'VAT_21', presentation: 'Tambor × 300 kg'),
        ]);
        $this->invoice('seed-j-np-8790', $nutripampa, 4, 8790, '2026-11-14', [
            $this->line($premix, '12', '41800', 'VAT_21', presentation: 'Bolsa × 25 kg'),
            $this->line($soyMeal, '2', '420000', 'VAT_10_5', unit: 'TN'),
        ]);
        // NC07: only 10 kg of the October molasses are left (worth 8.500 at 850 / kg).
        app(RegisterConsumptionUseCase::class)(StockOperationDTO::fromArray([
            'occurred_at' => '2026-11-25',
            'idempotency_key' => 'seed-j-np-molasses-use',
            'lines' => [['item_id' => $molasses->id, 'input_quantity' => '290', 'input_unit_id' => $this->unitId('KG')]],
        ]), $this->companyId);
    }

    /** Hacienda Secundaria (invoiced as Monotributo): a letter B invoice, VAT inside the price. */
    private function seedSecondaryCompany(): void
    {
        $sanRoque = $this->provider(SupplierDocumentsTestSeeder::VETERINARIA_SAN_ROQUE);
        $ivermectin = $this->item('Ivermectina 3,15% larga acción');
        if (!$sanRoque || !$ivermectin) {
            $this->command?->warn('CreditNoteInvoicesTestSeeder: falta el catálogo de Hacienda Secundaria. Se omite.');

            return;
        }

        $this->invoice('seed-j-sr-b-1350', $sanRoque, 3, 1350, '2026-11-18', [
            $this->line($ivermectin, '3', '54329', null, presentation: 'Frasco × 500 ml'),
        ], 'INVOICE_B');

        // NC10: 200 kg of molasses from each supplier (1.000 and 800 / kg), 300 kg used.
        $forrajes = $this->provider(SupplierDocumentsTestSeeder::FORRAJES_DEL_OESTE);
        $nutripampa = $this->provider(SupplierDocumentsTestSeeder::NUTRIPAMPA);
        $molasses = $this->item('Melaza de caña');
        if (!$forrajes || !$nutripampa || !$molasses) {
            $this->command?->warn('CreditNoteInvoicesTestSeeder: falta la melaza de Hacienda Secundaria. Se omite NC10.');

            return;
        }
        $this->invoice('seed-j-fo-b-210', $forrajes, 1, 210, '2026-11-03', [
            $this->line($molasses, '8', '25000', null, presentation: 'Bidón × 25 kg'),
        ], 'INVOICE_B');
        $this->invoice('seed-j-np-b-8855', $nutripampa, 4, 8855, '2026-11-06', [
            $this->line($molasses, '8', '20000', null, presentation: 'Bidón × 25 kg'),
        ], 'INVOICE_B');
        app(RegisterConsumptionUseCase::class)(StockOperationDTO::fromArray([
            'occurred_at' => '2026-11-28',
            'idempotency_key' => 'seed-j-hs-molasses-use',
            'lines' => [['item_id' => $molasses->id, 'input_quantity' => '300', 'input_unit_id' => $this->unitId('KG')]],
        ]), $this->companyId);
    }

    /** @param list<array<string, mixed>> $lines */
    private function invoice(string $key, Partner $provider, int $pointOfSale, int $number, string $date, array $lines, string $type = 'INVOICE_A'): void
    {
        app(RegisterFiscalDocumentUseCase::class)(FiscalDocumentDTO::fromArray([
            'provider_id' => $provider->id,
            'fiscal_document_type_id' => FiscalDocumentType::query()->where('code', $type)->value('id'),
            'point_of_sale' => $pointOfSale,
            'number' => $number,
            'issued_at' => $date,
            'idempotency_key' => $key,
            'lines' => $lines,
            'document_taxes' => [],
        ]), $this->companyId);
    }

    /** @return array<string, mixed> */
    /** A null VAT is a letter B line: the price already carries it and nothing is discriminated. */
    private function line(Item $item, string $quantity, string $price, ?string $vat, ?string $unit = null, ?string $presentation = null): array
    {
        return [
            'item_id' => $item->id,
            'input_quantity' => $quantity,
            'input_unit_id' => $unit === null ? null : $this->unitId($unit),
            'input_presentation_id' => $presentation === null ? null
                : ItemPresentation::query()->where('item_id', $item->id)->where('name', $presentation)->value('id'),
            'unit_price' => $price,
            'taxes' => $vat === null ? [] : [[
                'tax_id' => (int) Tax::query()->where('code', 'VAT')->value('id'),
                'tax_rate_id' => TaxRate::query()->where('code', $vat)->value('id'),
            ]],
        ];
    }

    private function unitId(string $code): int
    {
        return (int) UnitOfMeasure::withoutGlobalScopes()->where('company_id', $this->companyId)->where('code', $code)->value('id');
    }

    private function provider(string $cuit): ?Partner
    {
        return Partner::withoutGlobalScopes()->where('company_id', $this->companyId)->where('cuit', $cuit)->first();
    }

    private function item(string $name): ?Item
    {
        return Item::withoutGlobalScopes()->where('company_id', $this->companyId)->where('name', $name)->first();
    }
}

<?php

declare(strict_types=1);

namespace Database\Seeders;

use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

/**
 * What a new tenant starts with: catalogs, partners, stock, a clean rodeo and the entry order of the
 * sample ING-03 sheet. The test scenarios, each with its own batches and tags, are not part of it:
 * see TestScenariosSeeder.
 */
class TenantDatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        $this->call([
            UserSeeder::class,
            // The OWNER of the client, a member apart from the ADMIN test user.
            OwnerUserSeeder::class,
            // Development only: the FOREMAN member to try permissions (skipped outside local).
            ForemanUserSeeder::class,
            // Links every staff access to its employee, with sample contact data (development).
            StaffEmployeeSeeder::class,
            DocumentStatusSeeder::class,
            GestationLossReasonSeeder::class,
            DeathCauseSeeder::class,
            CaravanFieldMappingSeeder::class,
            BreedSeeder::class,
            ColorSeeder::class,
            AnimalCategorySeeder::class,
            LivestockHierarchySeeder::class,
            ActivitySeeder::class,
            // Catalog of weighing purposes; every seeder below that weighs depends on it.
            WeighingTypeSeeder::class,
            WorkTemplateSeeder::class,
            BatchTypeSeeder::class,
            // The second company: a small field whose batches share a single paddock.
            SecondaryCompanyLivestockSeeder::class,
            PathogenSeeder::class,
        ]);

        // Only the four fit bulls of the Torada; the other sanitary examples are a test scenario.
        $this->callWith(BullHealthSeeder::class, ['tags' => RodeoDemoSeeder::BULL_TAGS]);

        $this->call([
            // The rodeo: 5 batches in 5 paddocks, every animal with its category and its weights.
            // It needs the bulls above, and the stock examples below hang from its batches.
            RodeoDemoSeeder::class,
            // Base forages, annual and perennial, for every company (the company observer does not run here).
            ForageSeeder::class,
            // What each paddock is used for and its plants, with the paddocks left for crops. It needs the
            // forages above; the outlines below include its paddocks.
            PaddockCoverDemoSeeder::class,
            // The kinds of land of three of those paddocks (upland, midslope, lowlands).
            PaddockEnvironmentDemoSeeder::class,
            // Water in two of them: one still waterlogged, one already dry
            PaddockWaterloggingDemoSeeder::class,
            // How deep and how salty the water table of two of them is
            PaddockWaterTableDemoSeeder::class,
            // Outlines over the satellite photo for the paddocks of both companies (E4).
            PaddockBoundaryDemoSeeder::class,
            // Base units and categories for every company (the company observer does not run here),
            // then the catalog that backs the B1 screens: it needs the providers seeded above.
            CompanyItemCatalogSeeder::class,
            ItemCatalogTestSeeder::class,
            FiscalLineTestSeeder::class,
            // Provider documents and stock operations of the B2 screens, the delivery notes of
            // delivery C and the warehouses and transfers of delivery D, through the use cases.
            StockLedgerTestSeeder::class,
            DeliveryNoteTestSeeder::class,
            WarehouseTestSeeder::class,
            // Providers and items behind the sample invoices, credit notes and delivery notes in
            // docs/documentacion_arca/documentos_ejemplos (reuses La Ruta and Gasoil from above).
            SupplierDocumentsTestSeeder::class,
            // The invoices the delivery J credit notes (NC04 to NC06) credit, already in stock.
            CreditNoteInvoicesTestSeeder::class,
            // Semen stock (semen S-A): tanks, sires, lots and straws without lot.
            SemenStockTestSeeder::class,
            // Sanitary diagnostics module: catalogues, evidentiary protocols, portal access
            // links, and a final aptitude recomputation under the venereal rule (ADR-4).
            VeterinaryCatalogSeeder::class,
            DiagnosticProtocolSeeder::class,
            VeterinaryPortalAccessTokenSeeder::class,
            BullAptitudeRecalculationSeeder::class,
            // No order runs on the base: services, ING-03 sample orders, genetic traceability and the
            // rest of the sanitary examples are scenarios (TestScenariosSeeder).
        ]);
    }
}

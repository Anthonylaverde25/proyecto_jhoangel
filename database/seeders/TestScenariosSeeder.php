<?php

declare(strict_types=1);

namespace Database\Seeders;

use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

/**
 * The test scenarios, on top of the base seed: printed sheets and scans (DEST-01, PAR-01, CACT-01,
 * ING), the BLE reader, service, castration and weight-curve cases. Each one brings its own batches
 * and tags, so running them all adds about 40 batches to the 10 of the rodeo. For one scenario,
 * seed its class alone.
 *     php artisan tenants:seed --class=TestScenariosSeeder
 */
class TestScenariosSeeder extends Seeder
{
    use WithoutModelEvents;

    public function run(): void
    {
        $this->call([
            // First: it rewrites the sanitary history of every bull, so the scenarios below that
            // evaluate their own bulls (UnevaluatedTestBulls, FitTestBulls) go after it.
            SanitaryBullsScenarioSeeder::class,
            // Genetic traceability (0-3 generations, natural + AI + SG1 + pending paternity + risks).
            GeneticTraceabilityTestSeeder::class,
            LegacyLivestockScenarioSeeder::class,
            // AI service orders (semen S-B): a batch ready for AI and one already inseminating.
            InseminationServiceTestSeeder::class,
            // Tres toros sin historia sanitaria alguna y su contraparte con todos los parámetros
            // correctos (APTOS).
            UnevaluatedTestBullsSeeder::class,
            FitTestBullsSeeder::class,
            // Crías al pie DST-T-01..46 para las planillas de prueba DEST-01 (ai-agent/image_test/dest001).
            WeaningTestCalvesSeeder::class,
            // Vientres preñados PAR-V-01..36 y la orden de parición PA-20260929-0001 (PAR-01).
            BirthOrderTestSeeder::class,
            ActivityChangeTestAnimalsSeeder::class,
            Cact01ActivityChangeScanTestSeeder::class,
            // Escenario "Zoo": cada etapa del rodeo con sus animales reales y un destino vacío por
            // etapa, para probar las órdenes de transferencia contra la zootecnia.
            TransferOrderZootechnicsTestSeeder::class,
            // Ejemplos 3.1, 3.3 y 3.5 del plan de curva de peso: un lote cuyo promedio baja porque se
            // clasificaron los pesados, un destino que ya tenía animales, y un lote que queda vacío.
            BatchCompositionCurveSeeder::class,
            // Simulación histórica de ingresos progresivos en 'lote ejemplo peso 1' a lo largo de 5 meses.
            SimulateBatchProgressiveEntriesSeeder::class,
            // Dos lotes vacíos para pruebas interactivas de usuario.
            TestGraphBatchesSeeder::class,
            // Caravanas con número electrónico (032000000000001..012) que el simulador del lector BLE
            // vuelve a leer: ya registradas en la empresa activa y en Hacienda Secundaria.
            BleReaderTestCaravansSeeder::class,
            // Órdenes de ingreso de hacienda externa (ING-02): una en espera de DTE, una parcial con
            // su DTE cargado (ING-T-01..06) y un borrador, para probar /batches/external.
            EntryOrderTestSeeder::class,
            // Servicio sobre lote operacional: un rodeo en servicio con ingresos y salidas, uno con
            // tacto cargado (3 vacías) y uno listo para "Iniciar servicio" con toros aptos libres.
            ServiceOnOperationalBatchTestSeeder::class,
            // Revisión del lugar al mover toros: vacas vacías en el Este y el Norte, y un lote con terneras.
            PaddockMoveIntoServiceTestSeeder::class,
            // Entrega C1: Lote de prueba de castración con machos castrables y casos de borde.
            CastrationTestSeeder::class,
            // Vacas limpias ORD-V-01..12 para recorrer el ciclo de cría por órdenes con fechas pasadas.
            OrderCycleTestCowsSeeder::class,
            // Muertes MORT-* repartidas en el año para la consulta de mortandad (asistente, MCP, WhatsApp).
            MortalityTestSeeder::class,
            // Servicio SO-2026-951 ya tactado con vacas que entraron con y sin los 45 días de descanso
            // posparto (DESC-*): la comparación del diagnóstico de la orden.
            PostpartumRestTestSeeder::class,
            // Crías nacidas o destetadas sin pesar (PES-*), una por etapa del plazo: «Por pesar», el
            // aviso del tablero y lo que dice la IA antes de un pesaje (peso de hito o control).
            MilestoneWeighingTestSeeder::class,
            // Lotes y potreros (TEST) de las planillas de prueba manual (uso de los potreros, vaquillonas de
            // Recría, suelo y agua). Entre vueltas se rehacen con GrowingHeifersServiceResetSeeder.
            GrowingHeifersServiceTestSeeder::class,
        ]);
    }
}

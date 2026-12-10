<?php

declare(strict_types=1);

namespace Database\Seeders;

/**
 * The entry orders of the sample ING-03 sheets, so the test images of `ai-agent/image_test/ing003/`
 * can be loaded (a test scenario, also seeded by EntryOrderTestSeeder):
 *  - `ing03_12_identificacion_dos_lotes.png`: EN-20260928-0019, DTE DTE-TEST-ING-016, 6 Terneros
 *    Angus Negro received by count on 03/10/2026 without caravan, 3 machos in "Recría Macho (TEST
 *    ING)" (L1) and 3 hembras in "Reposición Vaquillonas (TEST ING)" (L2), its R1 issued to identify them;
 *  - `ing03_13_recepcion_transito.png`: EN-20260928-0020, DTE DTE-TEST-ING-017, 3 Terneros machos
 *    Braford of "Estancia El Trébol S.A." (Sección B) in transit without destination, its R1 issued
 *    to receive them (they go to the order's transit batch);
 *  - `ing03_14_recepcion_por_sexo.png`: EN-20260928-0021, DTE DTE-TEST-ING-018, 10 Terneros Angus
 *    Negro (5 machos, 5 hembras) of "Estancia El Trébol S.A." (Sección A) in transit, machos to
 *    "Recría Macho (TEST ING)" and hembras to "Reposición Vaquillonas (TEST ING)"; its R1 marks M/H;
 *  - `ing03_15_razas_por_codigo.png` and `ing03_16_razas_escritas.png`: EN-20260928-0022 and -0023,
 *    DTE DTE-TEST-ING-019 / -020, 10 Terneros of "Estancia El Trébol S.A." (Sección B), A Angus
 *    Colorado 5 machos and B Braford Colorado 5 hembras, each breed and sex to its batch; the R1 of
 *    the first writes the breed by code (A / B), the one of the second in words;
 *  - the samples of "tanda 1" (revisiones/entradas-salidas/14), images ing03_17 onward:
 *    EN-20260928-0024 by category (Vaca + Vaquillona), -0025 combined with transit, -0029 by breed,
 *    -0030 two pages (20 head), -0031 part received by count and part in transit, -0032 fewer head
 *    off the truck than the DTE, -0033 one head more.
 *
 * EntryOrderTestSeeder rebuilds these same orders together with the other test orders. Re-running
 * this one rebuilds only them (the caravans loaded from the images are erased):
 *     php artisan tenants:seed --class=EntryOrderSampleSheetSeeder
 */
class EntryOrderSampleSheetSeeder extends EntryOrderTestSeeder
{
    protected bool $sampleSheetOnly = true;
}

<?php

declare(strict_types=1);

namespace Database\Seeders;

/**
 * The entry order of the sample ING-03 sheet, part of the base seed so a fresh base can load the
 * test image `ai-agent/image_test/ing003/ing03_12_identificacion_dos_lotes.png` straight away:
 * EN-20260928-0019, DTE DTE-TEST-ING-016, 6 Terneros Angus Negro received by count on 03/10/2026
 * without caravan, 3 machos in "Recría Macho (TEST ING)" (L1) and 3 hembras in
 * "Reposición Vaquillonas (TEST ING)" (L2), and its sheet R1 issued to identify them.
 *
 * EntryOrderTestSeeder rebuilds this same order together with the other test orders. Re-running
 * this one rebuilds only it (the caravans loaded from the image are erased):
 *     php artisan tenants:seed --class=EntryOrderSampleSheetSeeder
 */
class EntryOrderSampleSheetSeeder extends EntryOrderTestSeeder
{
    protected bool $sampleSheetOnly = true;
}

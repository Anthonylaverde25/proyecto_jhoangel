<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// I7: compares every balance with its movements. Reports, never corrects: correcting is a count.
Artisan::command('stock:reconcile', function (\App\Core\Interfaces\IItemStockRepository $stocks) {
    $differences = $stocks->reconcile();
    if ($differences === []) {
        $this->info('Sin diferencias: cada saldo coincide con sus movimientos.');

        return 0;
    }
    foreach ($differences as $row) {
        $this->error("Empresa {$row['company_id']} · almacén {$row['warehouse_id']} · ítem {$row['item_id']}: " . implode('; ', $row['problems']));
    }

    return 1;
})->purpose('Compara cada saldo de stock con su libro de movimientos (I7)');

// Birth and weaning weights not taken within the company's scale: lost as milestone weights, each
// group raises its novedad. Reading the pending list does the same; this keeps the alerts fresh
// when nobody opens it. Run per tenant: `php artisan tenants:run milestone-weighings:expire`.
Artisan::command('milestone-weighings:expire', function (\App\Application\UseCases\MilestoneWeighings\ExpireMilestoneWeighingsUseCase $expire) {
    $count = $expire();
    $this->info($count === 0 ? 'Ninguna pesada de hito vencida.' : "{$count} pesada(s) de hito vencidas: se abrió su novedad.");

    return 0;
})->purpose('Vence las pesadas de nacimiento y destete fuera de plazo y abre su novedad');

\Illuminate\Support\Facades\Schedule::command('tenants:run milestone-weighings:expire')->dailyAt('03:00');

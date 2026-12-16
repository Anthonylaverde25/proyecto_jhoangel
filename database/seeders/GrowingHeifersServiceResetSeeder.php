<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\Company;
use Illuminate\Database\QueryException;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Starts the scenario of GrowingHeifersServiceTestSeeder over: deletes its batches (every name ending
 * in «(TEST)»), their animals, their service orders and its paddocks, and makes them again. An order
 * that also served a batch of the user, or a document that uses the animals, stops it with nothing
 * deleted. Only for a development database: it never runs with the others.
 *     php artisan tenants:seed --class=GrowingHeifersServiceResetSeeder
 */
class GrowingHeifersServiceResetSeeder extends Seeder
{
    private const NAMES = '% (TEST)';

    public function run(): void
    {
        $companyId = Company::query()->orderBy('id')->value('id');
        if ($companyId === null || app()->isProduction()) {
            $this->command?->warn('GrowingHeifersServiceResetSeeder: sólo para una base de desarrollo con empresa cargada. Se omite.');

            return;
        }

        $batchIds = $this->ids('batches', (int) $companyId);
        $paddockIds = $this->ids('paddocks', (int) $companyId);
        $animalIds = DB::table('caravans')->where('company_id', $companyId)
            ->where(fn ($q) => $q->where('identification', 'like', 'RH-%')->orWhereIn('batch_id', $batchIds))->pluck('id')->all();
        $orderIds = DB::table('service_order_batches')->whereIn('batch_id', $batchIds)->distinct()->pluck('service_order_id')->all();

        $foreign = DB::table('caravans')->whereIn('id', $animalIds)->where('identification', 'not like', 'RH-%')->exists()
            || DB::table('service_order_batches')->whereIn('service_order_id', $orderIds)->whereNotIn('batch_id', $batchIds)->exists()
            || DB::table('batch_paddock_stays')->whereIn('paddock_id', $paddockIds)->whereNotIn('batch_id', $batchIds)->exists();
        if ($foreign) {
            $this->command?->error('GrowingHeifersServiceResetSeeder: hay lotes o animales tuyos mezclados con los (TEST). No se borró nada.');

            return;
        }

        try {
            DB::transaction(function () use ($batchIds, $paddockIds, $animalIds, $orderIds): void {
                DB::table('caravan_gestations')->whereIn('service_order_id', $orderIds)->delete();
                foreach (['service_order_female_diagnoses', 'service_order_incidents', 'service_order_locations', 'service_order_bull_replacements', 'service_order_females', 'service_order_males', 'service_order_batches'] as $table) {
                    DB::table($table)->whereIn('service_order_id', $orderIds)->delete();
                }
                DB::table('service_orders')->whereIn('id', $orderIds)->delete();
                // Left by «Pasar a Recría», by the bulls that went back to their Torada and by a weighing.
                DB::table('transfer_orders')->whereIn('source_batch_id', $batchIds)->delete();
                DB::table('weighing_orders')->whereIn('batch_id', $batchIds)->delete();
                DB::table('bull_health_evaluations')->whereIn('caravan_id', $animalIds)->delete();
                DB::table('caravans')->whereIn('id', $animalIds)->delete();
                DB::table('batch_paddock_stays')->whereIn('batch_id', $batchIds)->delete();
                DB::table('batches')->whereIn('id', $batchIds)->delete();
                DB::table('paddocks')->whereIn('id', $paddockIds)->delete();
            });
        } catch (QueryException $e) {
            $this->command?->error('GrowingHeifersServiceResetSeeder: otro registro usa los datos (TEST) y no se borró nada. ' . $e->getMessage());

            return;
        }

        $this->call(GrowingHeifersServiceTestSeeder::class);
    }

    /** @return list<int> */
    private function ids(string $table, int $companyId): array
    {
        return DB::table($table)->where('company_id', $companyId)->where('name', 'like', self::NAMES)->pluck('id')->all();
    }
}

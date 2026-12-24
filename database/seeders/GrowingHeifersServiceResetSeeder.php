<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Core\Enums\BreedingStepKind;
use App\Models\Company;
use Illuminate\Database\QueryException;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Starts the scenario of GrowingHeifersServiceTestSeeder over: deletes its batches (every name ending
 * in «(TEST)»), their animals, their service orders, its paddocks and forages, and makes them again. An order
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
        // The new Cría batches the pregnant ones went to: part of the scenario whatever their name.
        $steps = DB::table('breeding_steps')->whereIn('source_batch_id', $batchIds)->get(['id', 'kind', 'target_batch_id']);
        $batchIds = array_values(array_unique([...$batchIds, ...$steps->where('kind', BreedingStepKind::NEW_BATCH->value)->pluck('target_batch_id')->all()]));
        $paddockIds = $this->ids('paddocks', (int) $companyId);
        $animalIds = DB::table('caravans')->where('company_id', $companyId)
            ->where(fn ($q) => $q->where('identification', 'like', 'RH-%')->orWhereIn('batch_id', $batchIds))->pluck('id')->all();
        $orderIds = DB::table('service_order_batches')->whereIn('batch_id', $batchIds)->distinct()->pluck('service_order_id')->all();

        // The calves of its females are the scenario's too, whatever the tag they got.
        $calfIds = DB::table('caravan_lineage')->whereIn('mother_id', $animalIds)->pluck('caravan_id')->all();
        $animalIds = array_values(array_unique([...$animalIds, ...$calfIds]));

        $foreign = DB::table('caravans')->whereIn('id', $animalIds)->whereNotIn('id', $calfIds)->where('identification', 'not like', 'RH-%')->exists()
            || DB::table('service_order_batches')->whereIn('service_order_id', $orderIds)->whereNotIn('batch_id', $batchIds)->exists()
            || DB::table('batch_paddock_stays')->whereIn('paddock_id', $paddockIds)->whereNotIn('batch_id', $batchIds)->exists();
        if ($foreign) {
            $this->command?->error('GrowingHeifersServiceResetSeeder: hay lotes o animales tuyos mezclados con los (TEST). No se borró nada.');

            return;
        }

        try {
            DB::transaction(function () use ($companyId, $batchIds, $paddockIds, $animalIds, $orderIds, $steps): void {
                DB::table('breeding_step_animals')->whereIn('breeding_step_id', $steps->pluck('id'))->delete();
                DB::table('breeding_steps')->whereIn('id', $steps->pluck('id'))->delete();
                // A birth order goes when it only had animals of the scenario.
                $births = DB::table('birth_order_animals')->whereIn('mother_caravan_id', $animalIds);
                $birthOrderIds = (clone $births)->distinct()->pluck('birth_order_id');
                $births->delete();
                DB::table('birth_orders')->whereIn('id', $birthOrderIds)
                    ->whereNotIn('id', DB::table('birth_order_animals')->select('birth_order_id'))->delete();
                DB::table('caravan_lineage')->whereIn('caravan_id', $animalIds)->delete();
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
                DB::table('paddock_forage_covers')->whereIn('paddock_id', $paddockIds)->delete();
                DB::table('paddock_waterloggings')->whereIn('paddock_id', $paddockIds)->delete();
                DB::table('paddock_water_table_readings')->whereIn('paddock_id', $paddockIds)->delete();
                DB::table('paddock_water_table_salinities')->whereIn('paddock_id', $paddockIds)->delete();
                DB::table('paddocks')->whereIn('id', $paddockIds)->delete();
                // The forages added while testing; one that a paddock of the user has stays.
                DB::table('forages')->where('company_id', $companyId)->whereNull('code')->where('name', 'like', self::NAMES)
                    ->whereNotIn('id', DB::table('paddock_cover_forages')->select('forage_id'))->delete();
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

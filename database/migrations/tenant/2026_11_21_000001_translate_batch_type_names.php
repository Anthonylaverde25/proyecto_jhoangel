<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Five batch types were seeded with English names ("Operational", "Internal Death"…) and the screens
 * show them as they are (the batch picker of the entries). Codes stay in English; names are what
 * the user reads. Only a type still carrying its English name is renamed: one the user renamed is
 * left alone.
 */
return new class extends Migration
{
    /** @var array<string, array{0: string, 1: string}> code => [English name, Spanish name] */
    private const NAMES = [
        'OPERATIONAL' => ['Operational', 'Operativo'],
        'QUARANTINE' => ['Quarantine', 'Cuarentena'],
        'INTERNAL_CONSUMPTION' => ['Internal Consumption', 'Consumo interno'],
        'INTERNAL_DEATH' => ['Internal Death', 'Muertes'],
        'INTERNAL_EXIT' => ['Internal Exit', 'Egresos'],
    ];

    public function up(): void
    {
        foreach (self::NAMES as $code => [$english, $spanish]) {
            DB::table('batch_types')->where('code', $code)->where('name', $english)->update(['name' => $spanish]);
        }
    }

    public function down(): void
    {
        foreach (self::NAMES as $code => [$english, $spanish]) {
            DB::table('batch_types')->where('code', $code)->where('name', $spanish)->update(['name' => $english]);
        }
    }
};

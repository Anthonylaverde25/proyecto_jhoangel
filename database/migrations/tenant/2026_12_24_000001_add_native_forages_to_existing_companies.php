<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Gives every existing company the native grasses of natural fields. The data is frozen here on
 * purpose, like in the first load. Idempotent: a company that already has the code, or added the
 * plant by hand with that name, keeps its own.
 */
return new class extends Migration
{
    /** @var list<array{0:string,1:string,2:string}> code, name, scientific name; all perennial grasses */
    private const FORAGES = [
        ['DALLISGRASS', 'Pasto miel', 'Paspalum dilatatum'],
        ['SILVER_BEARDGRASS', 'Cola de liebre', 'Bothriochloa laguroides'],
        ['CHILEAN_NEEDLEGRASS', 'Flechilla brava', 'Nassella neesiana'],
        ['FINE_NEEDLEGRASS', 'Flechilla fina', 'Nassella tenuis'],
        ['BLACK_NEEDLEGRASS', 'Flechilla negra', 'Piptochaetium napostaense'],
        ['BAHIAGRASS', 'Pasto horqueta', 'Paspalum notatum'],
        ['RED_BLUESTEM', 'Paja colorada', 'Andropogon lateralis'],
        ['NATIVE_BLUEGRASS', 'Poa', 'Poa ligularis'],
        ['SALTGRASS', 'Pelo de chancho', 'Distichlis spicata / D. scoparia'],
    ];

    public function up(): void
    {
        $now = now();

        foreach (DB::table('companies')->pluck('id') as $companyId) {
            foreach (self::FORAGES as [$code, $name, $scientificName]) {
                $exists = DB::table('forages')->where('company_id', $companyId)
                    ->where(fn ($q) => $q->where('code', $code)->orWhere('name', $name))
                    ->exists();
                if ($exists) {
                    continue;
                }
                DB::table('forages')->insert([
                    'company_id' => $companyId, 'code' => $code, 'name' => $name, 'scientific_name' => $scientificName,
                    'family' => 'GRASS', 'life_cycle' => 'PERENNIAL', 'is_active' => true,
                    'created_at' => $now, 'updated_at' => $now,
                ]);
            }
        }
    }

    /** Removes the ones no paddock uses; the others stay so its history keeps its plants. */
    public function down(): void
    {
        DB::table('forages')
            ->whereIn('code', array_column(self::FORAGES, 0))
            ->whereNotExists(fn ($q) => $q->from('paddock_cover_forages')->whereColumn('paddock_cover_forages.forage_id', 'forages.id'))
            ->delete();
    }
};

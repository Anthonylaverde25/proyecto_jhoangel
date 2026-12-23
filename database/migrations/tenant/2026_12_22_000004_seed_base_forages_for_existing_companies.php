<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Gives every existing company its base forages. The data is frozen here on purpose: later edits to
 * BaseForageCatalog must not change what this migration did. Idempotent: inserts only what is
 * missing by (company_id, code).
 */
return new class extends Migration
{
    /** @var list<array{0:string,1:string,2:string,3:string,4:string,5:bool}> code, name, scientific name, family, life cycle, active */
    private const FORAGES = [
        ['WHITE_OAT', 'Avena blanca', 'Avena sativa', 'GRASS', 'ANNUAL', true],
        ['BLACK_OAT', 'Avena negra', 'Avena strigosa', 'GRASS', 'ANNUAL', true],
        ['RYE', 'Centeno', 'Secale cereale', 'GRASS', 'ANNUAL', true],
        ['ANNUAL_RYEGRASS', 'Raigrás anual', 'Lolium multiflorum', 'GRASS', 'ANNUAL', true],
        ['FORAGE_BARLEY', 'Cebada forrajera', 'Hordeum vulgare', 'GRASS', 'ANNUAL', true],
        ['TRITICALE', 'Triticale', '× Triticosecale', 'GRASS', 'ANNUAL', true],
        ['MAIZE', 'Maíz', 'Zea mays', 'GRASS', 'ANNUAL', true],
        ['FORAGE_SORGHUM', 'Sorgo forrajero', 'Sorghum bicolor / S. × drummondii', 'GRASS', 'ANNUAL', true],
        ['GRAIN_SORGHUM', 'Sorgo granífero', 'Sorghum bicolor', 'GRASS', 'ANNUAL', true],
        ['FOXTAIL_MILLET', 'Moha', 'Setaria italica', 'GRASS', 'ANNUAL', true],
        ['PROSO_MILLET', 'Mijo común', 'Panicum miliaceum', 'GRASS', 'ANNUAL', true],
        ['RESCUEGRASS', 'Cebadilla criolla', 'Bromus catharticus', 'GRASS', 'ANNUAL', true],
        ['HAIRY_VETCH', 'Vicia villosa', 'Vicia villosa', 'LEGUME', 'ANNUAL', true],
        ['COMMON_VETCH', 'Vicia común', 'Vicia sativa', 'LEGUME', 'ANNUAL', true],
        ['SOYBEAN', 'Soja', 'Glycine max', 'LEGUME', 'ANNUAL', true],
        ['WHITE_SWEET_CLOVER', 'Trébol de olor blanco', 'Melilotus albus', 'LEGUME', 'ANNUAL', true],
        ['TALL_WHEATGRASS', 'Agropiro alargado', 'Thinopyrum ponticum', 'GRASS', 'PERENNIAL', true],
        ['TALL_FESCUE', 'Festuca alta', 'Festuca arundinacea', 'GRASS', 'PERENNIAL', true],
        ['PERENNIAL_RYEGRASS', 'Raigrás perenne', 'Lolium perenne', 'GRASS', 'PERENNIAL', true],
        ['ORCHARDGRASS', 'Pasto ovillo', 'Dactylis glomerata', 'GRASS', 'PERENNIAL', true],
        ['PHALARIS', 'Falaris bulboso', 'Phalaris aquatica', 'GRASS', 'PERENNIAL', true],
        ['GRAZING_BROME', 'Cebadilla perenne', 'Bromus stamineus', 'GRASS', 'PERENNIAL', true],
        ['PARODI_BROME', 'Cebadilla intermedia', 'Bromus parodii', 'GRASS', 'PERENNIAL', true],
        ['GATTON_PANIC', 'Gatton panic', 'Megathyrsus maximus', 'GRASS', 'PERENNIAL', true],
        ['WEEPING_LOVEGRASS', 'Pasto llorón', 'Eragrostis curvula', 'GRASS', 'PERENNIAL', true],
        ['RHODES_GRASS', 'Grama rhodes', 'Chloris gayana', 'GRASS', 'PERENNIAL', true],
        ['BUFFEL_GRASS', 'Buffel grass', 'Cenchrus ciliaris', 'GRASS', 'PERENNIAL', true],
        ['BRACHIARIA', 'Brachiaria', 'Urochloa brizantha', 'GRASS', 'PERENNIAL', true],
        ['DIGITARIA', 'Digitaria', 'Digitaria eriantha', 'GRASS', 'PERENNIAL', true],
        ['STAR_GRASS', 'Pasto estrella', 'Cynodon plectostachyus / C. nlemfuensis', 'GRASS', 'PERENNIAL', true],
        ['KLEIN_GRASS', 'Mijo perenne', 'Panicum coloratum', 'GRASS', 'PERENNIAL', true],
        ['ANGLETON_GRASS', 'Dicantio erecto', 'Dichanthium aristatum', 'GRASS', 'PERENNIAL', true],
        ['NADI_BLUE_GRASS', 'Dicantio rastrero', 'Dichanthium caricosum', 'GRASS', 'PERENNIAL', true],
        ['SETARIA', 'Setaria', 'Setaria sphacelata', 'GRASS', 'PERENNIAL', true],
        ['ELEPHANT_GRASS', 'Pasto elefante', 'Pennisetum purpureum', 'GRASS', 'PERENNIAL', true],
        ['PANGOLA_GRASS', 'Pasto pangola', 'Digitaria decumbens', 'GRASS', 'PERENNIAL', true],
        ['COLUMBUS_GRASS', 'Sorgo negro', 'Sorghum almum', 'GRASS', 'PERENNIAL', true],
        ['ALFALFA', 'Alfalfa', 'Medicago sativa', 'LEGUME', 'PERENNIAL', true],
        ['NARROWLEAF_TREFOIL', 'Lotus tenuis', 'Lotus tenuis', 'LEGUME', 'PERENNIAL', true],
        ['BIRDSFOOT_TREFOIL', 'Trébol de los cuernitos', 'Lotus corniculatus', 'LEGUME', 'PERENNIAL', true],
        ['WHITE_CLOVER', 'Trébol blanco', 'Trifolium repens', 'LEGUME', 'PERENNIAL', true],
        ['RED_CLOVER', 'Trébol rojo', 'Trifolium pratense', 'LEGUME', 'PERENNIAL', true],
        ['YELLOW_SWEET_CLOVER', 'Trébol de olor amarillo', 'Melilotus officinalis', 'LEGUME', 'PERENNIAL', true],
        ['LEUCAENA', 'Leucaena', 'Leucaena leucocephala', 'LEGUME', 'PERENNIAL', true],
        ['CHICORY', 'Achicoria forrajera', 'Cichorium intybus', 'OTHER', 'PERENNIAL', true],
        ['SUBTERRANEAN_CLOVER', 'Trébol subterráneo', 'Trifolium subterraneum', 'LEGUME', 'ANNUAL', false],
        ['BERSEEM_CLOVER', 'Trébol de Alejandría', 'Trifolium alexandrinum', 'LEGUME', 'ANNUAL', false],
        ['PERSIAN_CLOVER', 'Trébol persa', 'Trifolium resupinatum', 'LEGUME', 'ANNUAL', false],
        ['CRIMSON_CLOVER', 'Trébol encarnado', 'Trifolium incarnatum', 'LEGUME', 'ANNUAL', false],
        ['COWPEA', 'Caupí', 'Vigna unguiculata', 'LEGUME', 'ANNUAL', false],
        ['WHEAT', 'Trigo', 'Triticum aestivum', 'GRASS', 'ANNUAL', false],
        ['STRAWBERRY_CLOVER', 'Trébol frutilla', 'Trifolium fragiferum', 'LEGUME', 'PERENNIAL', false],
        ['ALSIKE_CLOVER', 'Trébol híbrido', 'Trifolium hybridum', 'LEGUME', 'PERENNIAL', false],
        ['TANGOLA_GRASS', 'Pasto tangola', 'Urochloa mutica × U. arrecta', 'GRASS', 'PERENNIAL', false],
        ['TIFTON_85', 'Tifton 85', 'Cynodon sp.', 'GRASS', 'PERENNIAL', false],
        ['NILE_GRASS', 'Pasto nilo', 'Acroceras macrum', 'GRASS', 'PERENNIAL', false],
        ['HUMIDICOLA', 'Brachiaria humidicola', 'Urochloa humidicola', 'GRASS', 'PERENNIAL', false],
        ['FESTULOLIUM', 'Festulolium', 'Festuca × Lolium', 'GRASS', 'PERENNIAL', false],
        ['HYBRID_RYEGRASS', 'Raigrás híbrido', 'Lolium × hybridum', 'GRASS', 'PERENNIAL', false],
    ];

    public function up(): void
    {
        $now = now();

        foreach (DB::table('companies')->pluck('id') as $companyId) {
            $existing = DB::table('forages')->where('company_id', $companyId)->whereNotNull('code')->pluck('code')->all();
            foreach (self::FORAGES as [$code, $name, $scientificName, $family, $lifeCycle, $isActive]) {
                if (in_array($code, $existing, true)) {
                    continue;
                }
                DB::table('forages')->insert([
                    'company_id' => $companyId, 'code' => $code, 'name' => $name, 'scientific_name' => $scientificName,
                    'family' => $family, 'life_cycle' => $lifeCycle, 'is_active' => $isActive,
                    'created_at' => $now, 'updated_at' => $now,
                ]);
            }
        }
    }

    /** Removes the base rows no paddock uses; the ones in use stay so its history keeps its plants. */
    public function down(): void
    {
        DB::table('forages')
            ->whereIn('code', array_column(self::FORAGES, 0))
            ->whereNotExists(fn ($q) => $q->from('paddock_cover_forages')->whereColumn('paddock_cover_forages.forage_id', 'forages.id'))
            ->delete();
    }
};

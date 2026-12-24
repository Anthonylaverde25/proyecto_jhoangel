<?php

declare(strict_types=1);

namespace App\Core\Catalogs;

use App\Core\Enums\ForageFamily;
use App\Core\Enums\ForageLifeCycle;

/**
 * Forages every company starts with: the ones sown in Argentina according to the INDEC 2018
 * agricultural census, INASE, INTA and UNRC, and a few native grasses of the natural fields. Pure
 * data; the seeding migrations keep their own frozen copy so later edits here never change what they
 * did. Names say the plant and never its use, which belongs to the paddock's period.
 *
 * Left out until an agronomist confirms the species: pasto romano, paspalum and aeschynomene.
 */
final class BaseForageCatalog
{
    /**
     * @return list<array{code:string,name:string,scientific_name:string,family:ForageFamily,life_cycle:ForageLifeCycle,is_active:bool}>
     */
    public function forages(): array
    {
        return [
            ...$this->rows($this->annual(), ForageLifeCycle::ANNUAL, true),
            ...$this->rows($this->perennial(), ForageLifeCycle::PERENNIAL, true),
            ...$this->rows($this->lessCommonAnnual(), ForageLifeCycle::ANNUAL, false),
            ...$this->rows($this->lessCommonPerennial(), ForageLifeCycle::PERENNIAL, false),
            ...$this->rows($this->nativePerennial(), ForageLifeCycle::PERENNIAL, true),
        ];
    }

    /**
     * @param list<array{0:string,1:string,2:string,3:ForageFamily}> $plants
     * @return list<array{code:string,name:string,scientific_name:string,family:ForageFamily,life_cycle:ForageLifeCycle,is_active:bool}>
     */
    private function rows(array $plants, ForageLifeCycle $lifeCycle, bool $isActive): array
    {
        return array_map(static fn (array $plant): array => [
            'code' => $plant[0],
            'name' => $plant[1],
            'scientific_name' => $plant[2],
            'family' => $plant[3],
            'life_cycle' => $lifeCycle,
            'is_active' => $isActive,
        ], $plants);
    }

    /**
     * Sown again every season. Active from the start.
     *
     * @return list<array{0:string,1:string,2:string,3:ForageFamily}>
     */
    private function annual(): array
    {
        return [
            ['WHITE_OAT', 'Avena blanca', 'Avena sativa', ForageFamily::GRASS],
            ['BLACK_OAT', 'Avena negra', 'Avena strigosa', ForageFamily::GRASS],
            ['RYE', 'Centeno', 'Secale cereale', ForageFamily::GRASS],
            ['ANNUAL_RYEGRASS', 'Raigrás anual', 'Lolium multiflorum', ForageFamily::GRASS],
            ['FORAGE_BARLEY', 'Cebada forrajera', 'Hordeum vulgare', ForageFamily::GRASS],
            ['TRITICALE', 'Triticale', '× Triticosecale', ForageFamily::GRASS],
            ['MAIZE', 'Maíz', 'Zea mays', ForageFamily::GRASS],
            ['FORAGE_SORGHUM', 'Sorgo forrajero', 'Sorghum bicolor / S. × drummondii', ForageFamily::GRASS],
            ['GRAIN_SORGHUM', 'Sorgo granífero', 'Sorghum bicolor', ForageFamily::GRASS],
            ['FOXTAIL_MILLET', 'Moha', 'Setaria italica', ForageFamily::GRASS],
            ['PROSO_MILLET', 'Mijo común', 'Panicum miliaceum', ForageFamily::GRASS],
            ['RESCUEGRASS', 'Cebadilla criolla', 'Bromus catharticus', ForageFamily::GRASS],
            ['HAIRY_VETCH', 'Vicia villosa', 'Vicia villosa', ForageFamily::LEGUME],
            ['COMMON_VETCH', 'Vicia común', 'Vicia sativa', ForageFamily::LEGUME],
            ['SOYBEAN', 'Soja', 'Glycine max', ForageFamily::LEGUME],
            ['WHITE_SWEET_CLOVER', 'Trébol de olor blanco', 'Melilotus albus', ForageFamily::LEGUME],
        ];
    }

    /**
     * Still there the following year, biennials included. Active from the start.
     *
     * @return list<array{0:string,1:string,2:string,3:ForageFamily}>
     */
    private function perennial(): array
    {
        return [
            ['TALL_WHEATGRASS', 'Agropiro alargado', 'Thinopyrum ponticum', ForageFamily::GRASS],
            ['TALL_FESCUE', 'Festuca alta', 'Festuca arundinacea', ForageFamily::GRASS],
            ['PERENNIAL_RYEGRASS', 'Raigrás perenne', 'Lolium perenne', ForageFamily::GRASS],
            ['ORCHARDGRASS', 'Pasto ovillo', 'Dactylis glomerata', ForageFamily::GRASS],
            ['PHALARIS', 'Falaris bulboso', 'Phalaris aquatica', ForageFamily::GRASS],
            ['GRAZING_BROME', 'Cebadilla perenne', 'Bromus stamineus', ForageFamily::GRASS],
            ['PARODI_BROME', 'Cebadilla intermedia', 'Bromus parodii', ForageFamily::GRASS],
            ['GATTON_PANIC', 'Gatton panic', 'Megathyrsus maximus', ForageFamily::GRASS],
            ['WEEPING_LOVEGRASS', 'Pasto llorón', 'Eragrostis curvula', ForageFamily::GRASS],
            ['RHODES_GRASS', 'Grama rhodes', 'Chloris gayana', ForageFamily::GRASS],
            ['BUFFEL_GRASS', 'Buffel grass', 'Cenchrus ciliaris', ForageFamily::GRASS],
            ['BRACHIARIA', 'Brachiaria', 'Urochloa brizantha', ForageFamily::GRASS],
            ['DIGITARIA', 'Digitaria', 'Digitaria eriantha', ForageFamily::GRASS],
            ['STAR_GRASS', 'Pasto estrella', 'Cynodon plectostachyus / C. nlemfuensis', ForageFamily::GRASS],
            ['KLEIN_GRASS', 'Mijo perenne', 'Panicum coloratum', ForageFamily::GRASS],
            ['ANGLETON_GRASS', 'Dicantio erecto', 'Dichanthium aristatum', ForageFamily::GRASS],
            ['NADI_BLUE_GRASS', 'Dicantio rastrero', 'Dichanthium caricosum', ForageFamily::GRASS],
            ['SETARIA', 'Setaria', 'Setaria sphacelata', ForageFamily::GRASS],
            ['ELEPHANT_GRASS', 'Pasto elefante', 'Pennisetum purpureum', ForageFamily::GRASS],
            ['PANGOLA_GRASS', 'Pasto pangola', 'Digitaria decumbens', ForageFamily::GRASS],
            ['COLUMBUS_GRASS', 'Sorgo negro', 'Sorghum almum', ForageFamily::GRASS],
            ['ALFALFA', 'Alfalfa', 'Medicago sativa', ForageFamily::LEGUME],
            ['NARROWLEAF_TREFOIL', 'Lotus tenuis', 'Lotus tenuis', ForageFamily::LEGUME],
            ['BIRDSFOOT_TREFOIL', 'Trébol de los cuernitos', 'Lotus corniculatus', ForageFamily::LEGUME],
            ['WHITE_CLOVER', 'Trébol blanco', 'Trifolium repens', ForageFamily::LEGUME],
            ['RED_CLOVER', 'Trébol rojo', 'Trifolium pratense', ForageFamily::LEGUME],
            ['YELLOW_SWEET_CLOVER', 'Trébol de olor amarillo', 'Melilotus officinalis', ForageFamily::LEGUME],
            ['LEUCAENA', 'Leucaena', 'Leucaena leucocephala', ForageFamily::LEGUME],
            ['CHICORY', 'Achicoria forrajera', 'Cichorium intybus', ForageFamily::OTHER],
        ];
    }

    /**
     * Regional or minor annuals: listed inactive, for whoever uses them to switch on.
     *
     * @return list<array{0:string,1:string,2:string,3:ForageFamily}>
     */
    private function lessCommonAnnual(): array
    {
        return [
            ['SUBTERRANEAN_CLOVER', 'Trébol subterráneo', 'Trifolium subterraneum', ForageFamily::LEGUME],
            ['BERSEEM_CLOVER', 'Trébol de Alejandría', 'Trifolium alexandrinum', ForageFamily::LEGUME],
            ['PERSIAN_CLOVER', 'Trébol persa', 'Trifolium resupinatum', ForageFamily::LEGUME],
            ['CRIMSON_CLOVER', 'Trébol encarnado', 'Trifolium incarnatum', ForageFamily::LEGUME],
            ['COWPEA', 'Caupí', 'Vigna unguiculata', ForageFamily::LEGUME],
            ['WHEAT', 'Trigo', 'Triticum aestivum', ForageFamily::GRASS],
        ];
    }

    /**
     * Regional or minor perennials: listed inactive, for whoever uses them to switch on.
     *
     * @return list<array{0:string,1:string,2:string,3:ForageFamily}>
     */
    private function lessCommonPerennial(): array
    {
        return [
            ['STRAWBERRY_CLOVER', 'Trébol frutilla', 'Trifolium fragiferum', ForageFamily::LEGUME],
            ['ALSIKE_CLOVER', 'Trébol híbrido', 'Trifolium hybridum', ForageFamily::LEGUME],
            ['TANGOLA_GRASS', 'Pasto tangola', 'Urochloa mutica × U. arrecta', ForageFamily::GRASS],
            ['TIFTON_85', 'Tifton 85', 'Cynodon sp.', ForageFamily::GRASS],
            ['NILE_GRASS', 'Pasto nilo', 'Acroceras macrum', ForageFamily::GRASS],
            ['HUMIDICOLA', 'Brachiaria humidicola', 'Urochloa humidicola', ForageFamily::GRASS],
            ['FESTULOLIUM', 'Festulolium', 'Festuca × Lolium', ForageFamily::GRASS],
            ['HYBRID_RYEGRASS', 'Raigrás híbrido', 'Lolium × hybridum', ForageFamily::GRASS],
        ];
    }

    /**
     * Native grasses of the natural fields: nobody sows them. Active from the start. An agronomist has
     * yet to confirm the list, above all the poa and the pelo de chancho.
     *
     * @return list<array{0:string,1:string,2:string,3:ForageFamily}>
     */
    private function nativePerennial(): array
    {
        return [
            ['DALLISGRASS', 'Pasto miel', 'Paspalum dilatatum', ForageFamily::GRASS],
            ['SILVER_BEARDGRASS', 'Cola de liebre', 'Bothriochloa laguroides', ForageFamily::GRASS],
            ['CHILEAN_NEEDLEGRASS', 'Flechilla brava', 'Nassella neesiana', ForageFamily::GRASS],
            ['FINE_NEEDLEGRASS', 'Flechilla fina', 'Nassella tenuis', ForageFamily::GRASS],
            ['BLACK_NEEDLEGRASS', 'Flechilla negra', 'Piptochaetium napostaense', ForageFamily::GRASS],
            ['BAHIAGRASS', 'Pasto horqueta', 'Paspalum notatum', ForageFamily::GRASS],
            ['RED_BLUESTEM', 'Paja colorada', 'Andropogon lateralis', ForageFamily::GRASS],
            ['NATIVE_BLUEGRASS', 'Poa', 'Poa ligularis', ForageFamily::GRASS],
            ['SALTGRASS', 'Pelo de chancho', 'Distichlis spicata / D. scoparia', ForageFamily::GRASS],
        ];
    }
}

<?php

declare(strict_types=1);

namespace App\Core\Catalogs;

use App\Core\Enums\UnitDimension;

/**
 * Units, categories and concepts every company starts with (D14). Pure data; migration M10 keeps its own
 * frozen copy so later edits here never change what it did. Every base category is a system
 * category: the software relies on it, so the company cannot rename, move or deactivate it.
 */
final class BaseItemCatalog
{
    /**
     * @return list<array{code:string,name:string,symbol:string,dimension:UnitDimension,factor:?string,is_base:bool,order:int}>
     */
    public function units(): array
    {
        return [
            ['code' => 'KG', 'name' => 'Kilogramo', 'symbol' => 'kg', 'dimension' => UnitDimension::MASS, 'factor' => '1', 'is_base' => true, 'order' => 1],
            ['code' => 'G', 'name' => 'Gramo', 'symbol' => 'g', 'dimension' => UnitDimension::MASS, 'factor' => '0.001', 'is_base' => false, 'order' => 2],
            ['code' => 'TN', 'name' => 'Tonelada', 'symbol' => 'tn', 'dimension' => UnitDimension::MASS, 'factor' => '1000', 'is_base' => false, 'order' => 3],
            ['code' => 'L', 'name' => 'Litro', 'symbol' => 'l', 'dimension' => UnitDimension::VOLUME, 'factor' => '1', 'is_base' => true, 'order' => 4],
            ['code' => 'ML', 'name' => 'Mililitro', 'symbol' => 'ml', 'dimension' => UnitDimension::VOLUME, 'factor' => '0.001', 'is_base' => false, 'order' => 5],
            ['code' => 'UNIT', 'name' => 'Unidad', 'symbol' => 'u', 'dimension' => UnitDimension::COUNT, 'factor' => '1', 'is_base' => true, 'order' => 6],
            ['code' => 'DOSE', 'name' => 'Dosis', 'symbol' => 'dosis', 'dimension' => UnitDimension::COUNT, 'factor' => null, 'is_base' => false, 'order' => 7],
            ['code' => 'HEAD', 'name' => 'Cabeza', 'symbol' => 'cab', 'dimension' => UnitDimension::COUNT, 'factor' => null, 'is_base' => false, 'order' => 8],
            ['code' => 'SERVICE', 'name' => 'Servicio', 'symbol' => 'serv', 'dimension' => UnitDimension::COUNT, 'factor' => null, 'is_base' => false, 'order' => 9],
            ['code' => 'HOUR', 'name' => 'Hora', 'symbol' => 'h', 'dimension' => UnitDimension::TIME, 'factor' => '1', 'is_base' => true, 'order' => 10],
            ['code' => 'WORKDAY', 'name' => 'Jornada', 'symbol' => 'jor', 'dimension' => UnitDimension::TIME, 'factor' => null, 'is_base' => false, 'order' => 11],
            ['code' => 'HA', 'name' => 'Hectárea', 'symbol' => 'ha', 'dimension' => UnitDimension::AREA, 'factor' => '1', 'is_base' => true, 'order' => 12],
            ['code' => 'M', 'name' => 'Metro', 'symbol' => 'm', 'dimension' => UnitDimension::LENGTH, 'factor' => '1', 'is_base' => true, 'order' => 13],
            ['code' => 'STRAW', 'name' => 'Pajuela', 'symbol' => 'paj', 'dimension' => UnitDimension::COUNT, 'factor' => null, 'is_base' => false, 'order' => 14],
        ];
    }

    /**
     * @return list<array{code:string,name:string,order:int}>
     */
    public function categories(): array
    {
        return [
            ['code' => 'HEALTH', 'name' => 'Sanidad', 'order' => 1],
            ['code' => 'LIVESTOCK_TREATMENT', 'name' => 'Tratamiento de ganado', 'order' => 2],
            ['code' => 'PADDOCK_TREATMENT', 'name' => 'Tratamiento de potrero', 'order' => 3],
            ['code' => 'FEED', 'name' => 'Alimentos', 'order' => 4],
            ['code' => 'NUTRITION', 'name' => 'Nutrición', 'order' => 5],
            ['code' => 'REPRODUCTION', 'name' => 'Reproducción', 'order' => 6],
            ['code' => 'SEMEN', 'name' => 'Semen', 'order' => 7],
            ['code' => 'IDENTIFICATION', 'name' => 'Identificación', 'order' => 8],
            ['code' => 'FUEL', 'name' => 'Combustibles', 'order' => 9],
            ['code' => 'MAINTENANCE', 'name' => 'Mantenimiento', 'order' => 10],
            ['code' => 'FREIGHT', 'name' => 'Fletes', 'order' => 11],
            ['code' => 'VET_SERVICES', 'name' => 'Servicios veterinarios', 'order' => 12],
            ['code' => 'FIELD_SERVICES', 'name' => 'Servicios de campo', 'order' => 13],
            ['code' => 'PROVIDER_DISCOUNTS', 'name' => 'Bonificaciones y descuentos', 'order' => 14],
        ];
    }

    /**
     * Concepts a credit note uses when it names no article (delivery J, H2): they keep the credit on
     * the paper without moving stock or changing a cost. A commercial bonus lowers what was bought
     * (RT 54 §103) but, naming no article, is not spread here; a prompt-payment discount is a
     * financial result and never lowers a cost.
     *
     * @return list<array{code:string,name:string,category:string,unit:string,type:string,description:string}>
     */
    public function items(): array
    {
        return [
            ['code' => 'BONIF-COM', 'name' => 'Bonificación comercial de proveedor', 'category' => 'PROVIDER_DISCOUNTS', 'unit' => 'SERVICE', 'type' => 'SERVICE',
                'description' => 'Bonificación por volumen o acuerdo comercial que no nombra un artículo. No mueve stock.'],
            ['code' => 'DTO-PP', 'name' => 'Descuento por pronto pago', 'category' => 'PROVIDER_DISCOUNTS', 'unit' => 'SERVICE', 'type' => 'SERVICE',
                'description' => 'Descuento financiero por pagar antes o al contado. No baja el costo de la mercadería.'],
        ];
    }
}

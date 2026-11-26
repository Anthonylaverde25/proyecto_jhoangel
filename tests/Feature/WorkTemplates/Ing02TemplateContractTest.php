<?php

declare(strict_types=1);

namespace Tests\Feature\WorkTemplates;

use App\Models\WorkTemplate;
use Tests\Feature\Veterinary\VeterinaryTestCase;

/**
 * The AI contract of the ING-02, the sheet of a purchase: the header of the purchase, each category
 * line N° 1..4 with its head, its sex (only a Ternero marks one) and its optional males and females,
 * and the RAZAS POR CATEGORÍA table, each line with the category number it belongs to. The fields
 * the purchase no longer asks (batch name, condition, age, weight range, sabe comer, garrapata) are
 * not read.
 */
class Ing02TemplateContractTest extends VeterinaryTestCase
{
    public function test_the_tenant_seed_registers_the_ing02_contract(): void
    {
        $template = WorkTemplate::withoutGlobalScopes()
            ->where('company_id', $this->company->id)
            ->where('code', 'ING-02')
            ->firstOrFail();

        $lines = array_merge(...array_map(
            fn (int $n) => ["categoria_{$n}", "cabezas_{$n}", "sexo_{$n}", "machos_{$n}", "hembras_{$n}"],
            range(1, 4)
        ));

        $this->assertSame('ENTRY', $template->category);
        $this->assertSame(
            ['orden_ingreso', 'proveedor', 'cuit_proveedor', 'establecimiento', 'renspa_origen', 'fecha_compra', 'responsable', ...$lines, 'peso_aprox', 'desbaste', 'observaciones'],
            array_column($template->schema_definition['header_fields'], 'name')
        );

        $columns = collect($template->schema_definition['table_columns'])->keyBy('name');

        $this->assertSame(['cat_nro', 'raza', 'pelaje', 'cabezas'], $columns->keys()->all());
        $this->assertFalse($columns['cat_nro']['required']);
        $this->assertFalse($columns['cabezas']['required']);
    }
}

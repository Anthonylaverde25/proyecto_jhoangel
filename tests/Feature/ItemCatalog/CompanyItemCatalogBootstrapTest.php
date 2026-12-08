<?php

declare(strict_types=1);

namespace Tests\Feature\ItemCatalog;

use App\Application\UseCases\Companies\BootstrapCompanyItemCatalogUseCase;
use App\Models\Company;
use App\Models\Item;
use App\Models\ItemCategory;
use App\Models\UnitOfMeasure;

/**
 * Every company starts with 14 units and 14 root system categories of its own (D14, DB6), and the two
 * provider discount concepts of delivery J (a commercial bonus and a prompt-payment discount).
 */
class CompanyItemCatalogBootstrapTest extends ItemCatalogTestCase
{
    public function test_a_new_company_receives_its_base_catalog(): void
    {
        $company = Company::create(['name' => 'Campo Nuevo Test']);

        $this->assertSame(14, UnitOfMeasure::withoutGlobalScopes()->where('company_id', $company->id)->count());
        $this->assertSame(14, ItemCategory::withoutGlobalScopes()->where('company_id', $company->id)->whereNull('parent_id')->where('is_system', true)->count());
        $this->assertSame(
            ['BONIF-COM' => 0, 'DTO-PP' => 0],
            Item::withoutGlobalScopes()->where('company_id', $company->id)->whereIn('code', ['BONIF-COM', 'DTO-PP'])
                ->orderBy('code')->pluck('track_stock', 'code')->map(fn ($v) => (int) $v)->all(),
        );
        $this->assertSame('Alimentos', ItemCategory::withoutGlobalScopes()->where('company_id', $company->id)->where('code', 'FEED')->value('name'));
        $this->assertSame(['LIVESTOCK_TREATMENT', 'PADDOCK_TREATMENT', 'SEMEN'], ItemCategory::withoutGlobalScopes()->where('company_id', $company->id)->whereIn('code', ['LIVESTOCK_TREATMENT', 'PADDOCK_TREATMENT', 'SEMEN'])->where('is_system', true)->orderBy('code')->pluck('code')->all());
        $this->assertSame(6, UnitOfMeasure::withoutGlobalScopes()->where('company_id', $company->id)->where('is_base', true)->count());
    }

    public function test_running_it_again_neither_duplicates_nor_overwrites(): void
    {
        $company = Company::create(['name' => 'Campo Nuevo Test']);
        UnitOfMeasure::withoutGlobalScopes()->where('company_id', $company->id)->where('code', 'KG')
            ->update(['name' => 'Kilo']);

        Item::withoutGlobalScopes()->where('company_id', $company->id)->where('code', 'DTO-PP')
            ->update(['name' => 'Pronto pago']);

        app(BootstrapCompanyItemCatalogUseCase::class)((int) $company->id);

        // The concept renamed by the company is neither duplicated nor renamed back.
        $this->assertSame(2, Item::withoutGlobalScopes()->where('company_id', $company->id)->whereIn('code', ['BONIF-COM', 'DTO-PP'])->count());
        $this->assertSame('Pronto pago', Item::withoutGlobalScopes()->where('company_id', $company->id)->where('code', 'DTO-PP')->value('name'));

        $this->assertSame(14, UnitOfMeasure::withoutGlobalScopes()->where('company_id', $company->id)->count());
        $this->assertSame('Kilo', UnitOfMeasure::withoutGlobalScopes()->where('company_id', $company->id)->where('code', 'KG')->value('name'));
    }

    public function test_each_company_lists_only_its_own_units(): void
    {
        $this->apiAs('POST', '/units-of-measure', [
            'code' => 'ARR', 'name' => 'Arroba', 'symbol' => '@', 'dimension' => 'MASS', 'factor_to_base' => 11.5,
        ])->assertStatus(201);

        $own = array_column($this->apiAs('GET', '/units-of-measure')->assertOk()->json(), 'code');
        $other = array_column($this->asOther(fn () => $this->apiAs('GET', '/units-of-measure'))->json(), 'code');

        $this->assertContains('ARR', $own);
        $this->assertNotContains('ARR', $other);
        $this->assertContains('KG', $other);
    }
}

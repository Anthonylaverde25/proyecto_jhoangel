<?php

declare(strict_types=1);

namespace Tests\Feature;

use Tests\Concerns\ActsAsCompanyOwner;
use App\Models\AnimalCategory;
use App\Models\AnimalSubcategory;
use App\Models\BatchType;
use App\Models\BatchTypeCategory;
use App\Models\Company;
use App\Models\Tenant;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

/**
 * The categories each batch type is meant to receive: seeded with the catalogue and served by
 * GET /batch-types, so a transfer can suggest the destination batch of each group of animals.
 */
class BatchTypeAcceptedCategoriesTest extends TestCase
{
    use ActsAsCompanyOwner;

    private Tenant $tenant;
    private Company $company;

    protected function setUp(): void
    {
        parent::setUp();

        Artisan::call('migrate');
        $this->tenant = Tenant::create(['id' => 'test-tenant-' . uniqid()]);
        $this->tenant->domains()->create(['domain' => 'test.localhost']);
        tenancy()->initialize($this->tenant);

        $this->company = Company::first();
        $this->assertNotNull($this->company);

        $companyContext = new \App\Core\Contexts\CompanyContext();
        $companyContext->setCompanyId($this->company->id);
        $this->app->instance(\App\Core\Interfaces\ICompanyContext::class, $companyContext);

        $this->actAsOwnerOfEveryCompany();
    }

    protected function tearDown(): void
    {
        if (tenancy()->initialized) {
            tenancy()->end();
        }

        $this->tenant->delete();
        Artisan::call('migrate:rollback');

        parent::tearDown();
    }

    /** @return list<array{0: string, 1: ?string}> category and subcategory codes of a type */
    private function acceptedBy(string $typeCode): array
    {
        $typeId = BatchType::where('code', $typeCode)->value('id');

        return BatchTypeCategory::where('batch_type_id', $typeId)
            ->get()
            ->map(fn (BatchTypeCategory $row) => [
                AnimalCategory::find($row->animal_category_id)?->code,
                $row->animal_subcategory_id ? AnimalSubcategory::find($row->animal_subcategory_id)?->code : null,
                $row->sex,
            ])
            ->sortBy(fn (array $row) => implode(':', [$row[0], $row[1] ?? '', $row[2] ?? '']))
            ->values()
            ->all();
    }

    public function test_recria_types_receive_their_categories(): void
    {
        $this->assertSame([['VAQUILLONA', 'REPOSICION', null]], $this->acceptedBy('GROWING_REPLACEMENT_FEMALES'));
        $this->assertSame([['TORITO', null, null]], $this->acceptedBy('GROWING_REPLACEMENT_BULLS'));
        $this->assertSame([['VAQUILLONA', null, null]], $this->acceptedBy('GROWING_HEIFERS'));
        // One category per type: a novillo goes to "Novillos de Recría", never to "Novillitos".
        $this->assertSame([['NOVILLITO', null, null]], $this->acceptedBy('GROWING_STEERS'));
        $this->assertSame([['NOVILLO', null, null]], $this->acceptedBy('GROWING_ADULT_STEERS'));
        // Ternero carries no sex: the calf types split by sex say it themselves.
        $this->assertSame([['TERNERO', null, 'M']], $this->acceptedBy('GROWING_MALE_CALVES'));
        $this->assertSame([['TERNERO', null, 'H']], $this->acceptedBy('GROWING_FEMALE_CALVES'));
        $this->assertSame([['TERNERO', null, null]], $this->acceptedBy('GROWING_CALVES'));
        $this->assertSame(
            [['NOVILLITO', null, null], ['NOVILLO', null, null], ['TERNERO', null, null], ['TORITO', null, null], ['VAQUILLONA', null, null]],
            $this->acceptedBy('GROWING_MIXED')
        );
    }

    public function test_cross_cutting_types_receive_no_specific_category(): void
    {
        $this->assertSame([], $this->acceptedBy('OPERATIONAL'));
        $this->assertSame([], $this->acceptedBy('RESERVE'));
    }

    public function test_seeding_twice_does_not_duplicate_the_mapping(): void
    {
        $before = BatchTypeCategory::count();

        $this->seed(\Database\Seeders\BatchTypeSeeder::class);

        $this->assertSame($before, BatchTypeCategory::count());
    }

    public function test_batch_types_endpoint_serves_the_accepted_categories(): void
    {
        $torito = AnimalCategory::where('code', 'TORITO')->value('id');

        $response = $this->getJson('http://test.localhost/api/batch-types', ['X-Company-ID' => (string) $this->company->id]);

        $response->assertOk();
        $types = collect($response->json())->keyBy('code');

        $this->assertSame(
            [['category_id' => $torito, 'subcategory_id' => null, 'sex' => null]],
            $types['GROWING_REPLACEMENT_BULLS']['accepted_categories']
        );
        $this->assertSame('M', $types['GROWING_MALE_CALVES']['accepted_categories'][0]['sex']);
        $this->assertSame([], $types['OPERATIONAL']['accepted_categories']);
    }
}

<?php

declare(strict_types=1);

namespace Tests\Feature\Veterinary;

use App\Core\Enums\SystemRole;
use App\Infrastructure\Access\RoleIds;
use App\Models\Batch;
use App\Models\Caravan;
use App\Models\Company;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Veterinarian;
use Database\Seeders\FitTestBullsSeeder;
use Database\Seeders\SanitaryBullsScenarioSeeder;
use Database\Seeders\UnevaluatedTestBullsSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Shared fixture for the sanitary diagnostics module.
 *
 * Creating the tenant runs stancl/tenancy's CreateDatabase -> MigrateDatabase -> SeedDatabase
 * pipeline, so TenantDatabaseSeeder has already loaded the catalogues, the evidentiary
 * protocols and the demo portal links by the time a test body runs. Seeding again here would
 * duplicate diagnoses and skew every count.
 */
abstract class VeterinaryTestCase extends TestCase
{
    protected Tenant $tenant;
    protected Company $company;
    protected User $user;
    protected string $host;

    /** Tests that read the TR bulls, their protocols or the extraction acts seed that scenario. */
    protected bool $seedsSanitaryExamples = false;

    protected function setUp(): void
    {
        parent::setUp();

        Artisan::call('migrate');

        $suffix = uniqid();
        $this->host = 'test-vet-' . $suffix . '.localhost';

        $this->tenant = Tenant::create(['id' => 'test-vet-' . $suffix]);
        $this->tenant->domains()->create(['domain' => $this->host]);
        tenancy()->initialize($this->tenant);

        Artisan::call('tenants:migrate');

        $this->company = Company::first() ?? Company::create([
            'name' => 'Cabaña de Prueba Sanitaria',
            'cuit' => '30-71999999-9',
        ]);

        $companyContext = new \App\Core\Contexts\CompanyContext();
        $companyContext->setCompanyId($this->company->id);
        $this->app->instance(\App\Core\Interfaces\ICompanyContext::class, $companyContext);

        $this->user = User::first() ?? User::create([
            'name' => 'Administrador de Prueba',
            'email' => 'admin@prueba.com',
            'password' => bcrypt('secret123'),
        ]);

        $this->linkUserToCompany($this->user, $this->company->id);

        $this->withoutSeededPaddocks();

        // The sanitary examples (TR-001..030, their protocols and extraction acts), the fit and the
        // never evaluated test bulls are scenarios, not part of the base seed. The sanitary one goes
        // first: it rewrites the sanitary history of every bull.
        if ($this->seedsSanitaryExamples) {
            $this->seed(SanitaryBullsScenarioSeeder::class);
        }
        $this->seed(FitTestBullsSeeder::class);
        $this->seed(UnevaluatedTestBullsSeeder::class);
    }

    protected function tearDown(): void
    {
        if (tenancy()->initialized) {
            tenancy()->end();
        }

        parent::tearDown();
    }

    /**
     * Links the user to the company with a role (OWNER by default: the fixture's user is the
     * owner unless a test is about permissions). Accepts the legacy text ('veterinarian').
     */
    protected function linkUserToCompany(User $user, int $companyId, string|SystemRole $role = SystemRole::OWNER): void
    {
        $role = $role instanceof SystemRole ? $role : (SystemRole::tryFrom($role) ?? SystemRole::fromLegacy($role));
        $roleId = RoleIds::of($role);

        $exists = DB::table('company_user')
            ->where('user_id', $user->id)
            ->where('company_id', $companyId)
            ->exists();

        if ($exists) {
            DB::table('company_user')
                ->where('user_id', $user->id)
                ->where('company_id', $companyId)
                ->update(['role_id' => $roleId, 'updated_at' => now()]);

            return;
        }

        DB::table('company_user')->insert([
            'company_id' => $companyId,
            'user_id' => $user->id,
            'role_id' => $roleId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    protected function url(string $path): string
    {
        return 'http://' . $this->host . '/api' . $path;
    }

    /**
     * @return \Illuminate\Testing\TestResponse
     */
    protected function apiAs(string $method, string $path, array $payload = [])
    {
        return $this->actingAs($this->user, 'sanctum')
            ->withHeader('X-Company-ID', (string) $this->company->id)
            ->json($method, $this->url($path), $method === 'POST' ? self::declaringUnweighed($path, $payload) : $payload);
    }

    /**
     * Births and weanings take each calf's weight or "se pesa después". Tests about something else
     * send no weights: they declare it by default. A test about the weight sends its own value
     * (`no_pesado`, `not_weighed_rest`), which wins.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public static function declaringUnweighed(string $path, array $payload): array
    {
        if (preg_match('#/work-templates/(dest|par)-01/process#', $path) === 1) {
            $payload['rows'] = array_map(
                static fn (array $row): array => ['no_pesado' => ($row['peso'] ?? null) === null, ...$row],
                (array) ($payload['rows'] ?? [])
            );

            return $payload;
        }

        $declares = preg_match('#^/(weaning|birth)-orders/(register|ai-register|ai-execute|ai-births|\d+/execute)$#', $path) === 1;

        return $declares ? ['not_weighed_rest' => true, ...$payload] : $payload;
    }

    protected function veterinarian(string $licenseNumber): Veterinarian
    {
        return Veterinarian::withoutGlobalScopes()
            ->where('company_id', $this->company->id)
            ->where('license_number', $licenseNumber)
            ->firstOrFail();
    }

    /**
     * @return list<Caravan>
     */
    protected function bulls(int $count): array
    {
        return Caravan::withoutGlobalScopes()
            ->where('company_id', $this->company->id)
            ->whereIn('sex', ['M', 'MACHO', 'MALE'])
            ->orderBy('identification')
            ->limit($count)
            ->get()
            ->all();
    }

    /**
     * Gives a catalogue professional a login with the portal role, so a test can act as them.
     * ADR-7: the role lives on `company_user` and the catalogue row points at the account.
     */
    protected function portalUserFor(Veterinarian $veterinarian, string $email): User
    {
        $user = User::firstOrCreate(
            ['email' => $email],
            ['name' => $veterinarian->name, 'password' => bcrypt('secret123')]
        );

        $this->linkUserToCompany($user, (int) $this->company->id, 'veterinarian');

        Veterinarian::withoutGlobalScopes()
            ->where('id', $veterinarian->id)
            ->update(['user_id' => $user->id]);

        return $user;
    }

    /**
     * @return \Illuminate\Testing\TestResponse
     */
    protected function apiAsUser(User $user, string $method, string $path, array $payload = [])
    {
        return $this->actingAs($user, 'sanctum')
            ->withHeader('X-Company-ID', (string) $this->company->id)
            ->json($method, $this->url($path), $payload);
    }

    protected function pathogenId(string $code): int
    {
        return (int) \App\Models\Pathogen::where('code', $code)->firstOrFail()->id;
    }

    protected function anyBatch(): Batch
    {
        return Batch::withoutGlobalScopes()
            ->where('company_id', $this->company->id)
            ->orderBy('id')
            ->firstOrFail();
    }

    /** An active castration on the animal: only a castrated male becomes novillito or novillo. */
    protected function registerCastration(\App\Models\Caravan $animal): void
    {
        \Illuminate\Support\Facades\DB::table('caravan_castrations')->insert([
            'company_id' => $animal->company_id,
            'caravan_id' => $animal->id,
            'castrated_on' => now()->subDays(30)->toDateString(),
            'from_category_id' => $animal->category_id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}

<?php

declare(strict_types=1);

namespace Tests\Feature\Access;

use App\Core\Access\PermissionCatalog;
use App\Core\Enums\PartnerRole;
use App\Core\Enums\SystemRole;
use App\Models\ExitOrderAnimal;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Feature\ExitOrders\ExitOrderTestCase;

/**
 * Roles and permissions over the commercial module: OWNER and ADMIN hold all of it; FOREMAN
 * (encargado) holds none of it but executes the orders the commercial side issued, sees the
 * buyer and the prices there, and keeps the agreed price when loading the truck.
 */
class CommercialAccessTest extends ExitOrderTestCase
{
    private User $foreman;

    protected function setUp(): void
    {
        parent::setUp();

        $this->foreman = User::create([
            'name' => 'Encargado',
            'email' => 'encargado-' . uniqid() . '@prueba.com',
            'password' => bcrypt('secret123'),
        ]);
        $this->linkUserToCompany($this->foreman, (int) $this->company->id, SystemRole::FOREMAN);
    }

    public function test_the_catalog_and_the_system_roles_are_loaded_by_the_migrations(): void
    {
        $this->assertSame(['commercial', 'herd', 'settings', 'breeding', 'health'], DB::table('modules')->orderBy('sort_order')->pluck('code')->all());
        $this->assertSame(count(PermissionCatalog::codes()), DB::table('permissions')->count());
        $this->assertSame(
            ['ADMIN', 'FOREMAN', 'OWNER', 'VETERINARIAN'],
            DB::table('roles')->orderBy('code')->pluck('code')->all()
        );

        $grants = fn (string $role) => DB::table('permission_role')
            ->join('roles', 'roles.id', '=', 'permission_role.role_id')
            ->join('permissions', 'permissions.id', '=', 'permission_role.permission_id')
            ->where('roles.code', $role)
            ->pluck('permissions.code');

        $this->assertCount(count(PermissionCatalog::codes()), $grants('OWNER'));
        $this->assertCount(18, $grants('FOREMAN'));
        $this->assertFalse($grants('FOREMAN')->contains(fn (string $code) => str_starts_with($code, 'commercial.')));
        $this->assertFalse($grants('FOREMAN')->contains(fn (string $code) => str_ends_with($code, '.void')));
        $this->assertCount(0, $grants('VETERINARIAN'));
    }

    public function test_me_answers_the_role_and_the_permissions_of_each_company(): void
    {
        $company = collect($this->as($this->foreman, 'GET', '/me')->assertOk()->json('companies'))
            ->firstWhere('id', $this->company->id);

        $this->assertSame('FOREMAN', $company['role']);
        $this->assertSame('Encargado', $company['role_name']);
        $this->assertContains('herd.orders.execute', $company['permissions']);
        $this->assertNotContains('commercial.sales.view', $company['permissions']);

        $owner = collect($this->apiAs('GET', '/me')->assertOk()->json('companies'))->firstWhere('id', $this->company->id);
        $this->assertSame('OWNER', $owner['role']);
        $this->assertContains('commercial.purchases.void', $owner['permissions']);
    }

    public function test_the_foreman_is_kept_out_of_purchases_sales_and_partners(): void
    {
        foreach ([
            ['GET', '/fiscal-documents'],
            ['GET', '/delivery-notes/pending'],
            ['GET', '/fiscal-discrepancies'],
            ['GET', '/partners'],
            ['GET', '/partners/' . $this->buyer->id],
            ['GET', '/providers'],
            ['GET', '/exit-orders/animals'],
            ['POST', '/exit-orders'],
            ['POST', '/entry-orders'],
        ] as [$method, $path]) {
            $this->as($this->foreman, $method, $path)
                ->assertForbidden()
                ->assertJsonPath('code', 'FORBIDDEN');
        }

        $this->apiAs('GET', '/fiscal-documents')->assertOk();
        $this->apiAs('GET', '/partners')->assertOk();
    }

    public function test_the_foreman_finds_and_executes_the_issued_order_with_the_buyer_and_its_prices(): void
    {
        $steer = $this->steer('ACC-01');
        $orderId = $this->issue([$steer], [
            'agreed_prices' => [['caravan_id' => $steer->id, 'price_per_kg' => 2100]],
        ])->assertStatus(201)->json('id');

        $this->as($this->foreman, 'GET', '/exit-orders')->assertOk();
        $this->as($this->foreman, 'GET', "/exit-orders/{$orderId}")
            ->assertOk()
            ->assertJsonPath('buyer.name', $this->buyer->name);

        $this->as($this->foreman, 'POST', "/exit-orders/{$orderId}/cancel", ['reason' => 'No'])->assertForbidden();

        // A price of their own is ignored: the load keeps what the sale agreed.
        $this->as($this->foreman, 'POST', "/exit-orders/{$orderId}/execute", [
            'exit_date' => now()->toDateString(),
            'lines' => [$this->line($steer, ['weight_kg' => 400, 'price_per_kg' => 1, 'amount' => 5])],
        ])->assertOk();

        $line = ExitOrderAnimal::query()->where('exit_order_id', $orderId)->where('caravan_id', $steer->id)->firstOrFail();
        $this->assertEqualsWithDelta(2100, (float) $line->price_per_kg, 0.001);
        $this->assertEqualsWithDelta(840000, (float) $line->amount, 0.001);
    }

    public function test_the_owner_still_sets_the_price_of_the_load(): void
    {
        $steer = $this->steer('ACC-02');
        $orderId = $this->issue([$steer], [
            'agreed_prices' => [['caravan_id' => $steer->id, 'price_per_kg' => 2100]],
        ])->assertStatus(201)->json('id');

        $this->execute($orderId, [$this->line($steer, ['weight_kg' => 400, 'price_per_kg' => 2200])])->assertOk();

        $line = ExitOrderAnimal::query()->where('exit_order_id', $orderId)->where('caravan_id', $steer->id)->firstOrFail();
        $this->assertEqualsWithDelta(2200, (float) $line->price_per_kg, 0.001);
    }

    public function test_a_single_grant_opens_one_side_until_it_expires(): void
    {
        $this->partner('Proveedor Lado A', [PartnerRole::SUPPLIER_ITEMS]);
        $grantId = $this->grant($this->foreman, 'commercial.suppliers.view');

        $roles = collect($this->as($this->foreman, 'GET', '/partners')->assertOk()->json())
            ->flatMap(fn (array $partner) => $partner['roles']);
        $this->assertNotEmpty($roles);
        $this->assertTrue($roles->every(fn (string $role) => PartnerRole::from($role)->isSupplier()));

        // The buyer is a customer only: still out of reach.
        $this->as($this->foreman, 'GET', '/partners/' . $this->buyer->id)->assertForbidden();
        // Seeing is not editing the card.
        $supplier = collect($this->as($this->foreman, 'GET', '/partners')->json())->first();
        $this->as($this->foreman, 'PUT', '/partners/' . $supplier['id'], ['name' => 'Otro nombre', 'cuit' => $supplier['cuit']])
            ->assertForbidden();

        DB::table('company_user_permissions')->where('id', $grantId)->update(['expires_at' => now()->subMinute()]);
        $this->as($this->foreman, 'GET', '/partners')->assertForbidden();
    }

    public function test_purchases_may_create_a_supplier_from_the_selector_but_not_a_customer(): void
    {
        $this->grant($this->foreman, 'commercial.purchases.write');

        $this->as($this->foreman, 'POST', '/partners', [
            'name' => 'Proveedor Rápido',
            'cuit' => '20-12345678-6',
            'roles' => [PartnerRole::SUPPLIER_ITEMS->value],
        ])->assertStatus(201);

        $this->as($this->foreman, 'POST', '/partners', [
            'name' => 'Cliente Rápido',
            'cuit' => '20-30111222-0',
            'roles' => [PartnerRole::CUSTOMER_ITEMS->value],
        ])->assertForbidden();
    }

    private function as(User $user, string $method, string $path, array $payload = []): TestResponse
    {
        return $this->actingAs($user, 'sanctum')
            ->withHeader('X-Company-ID', (string) $this->company->id)
            ->json($method, $this->url($path), $payload);
    }

    private function grant(User $user, string $code): int
    {
        $membershipId = DB::table('company_user')
            ->where('user_id', $user->id)
            ->where('company_id', $this->company->id)
            ->value('id');

        return (int) DB::table('company_user_permissions')->insertGetId([
            'company_user_id' => $membershipId,
            'permission_id' => DB::table('permissions')->where('code', $code)->value('id'),
            'granted_by_user_id' => $this->user->id,
            'starts_at' => now()->subMinute(),
            'expires_at' => now()->addDay(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}

<?php

declare(strict_types=1);

namespace Tests\Feature\Access;

use App\Core\Enums\SystemRole;
use App\Mail\MemberInvitationMail;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Veterinary\VeterinaryTestCase;

/**
 * "Usuarios y permisos": the owner and the administrator manage who enters the company, within
 * their rank; a member created with an initial password replaces it; single grants open one door
 * until they expire or are revoked.
 */
class CompanyMembersTest extends VeterinaryTestCase
{
    private User $admin;
    private User $foreman;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = $this->member('admin', SystemRole::ADMIN);
        $this->foreman = $this->member('encargado', SystemRole::FOREMAN);
    }

    public function test_the_owner_lists_members_and_the_foreman_cannot(): void
    {
        $members = collect($this->as($this->user, 'GET', '/company/members')->assertOk()->json('members'))->keyBy('user.id');

        $this->assertSame('OWNER', $members[$this->user->id]['role']['code']);
        $this->assertTrue($members[$this->user->id]['is_self']);
        $this->assertFalse($members[$this->user->id]['can_manage']);
        $this->assertTrue($members[$this->foreman->id]['can_manage']);

        $this->as($this->foreman, 'GET', '/company/members')->assertForbidden();
        $this->as($this->foreman, 'GET', '/company/access-catalog')->assertForbidden();
    }

    public function test_a_member_created_with_an_initial_password_must_replace_it(): void
    {
        $created = $this->as($this->user, 'POST', '/company/members', [
            'first_name' => 'Peón',
            'last_name' => 'Nuevo',
            'phone' => '+54 9 11 4444-0000',
            'email' => 'Peon.Nuevo@campo.com',
            'password' => 'inicial123',
            'role' => 'FOREMAN',
        ])->assertStatus(201)->assertJsonPath('role.code', 'FOREMAN')->assertJsonPath('must_change_password', true);

        $this->assertSame('peon.nuevo@campo.com', $created->json('user.email'));

        // The account comes with its employee in this company, and the account takes its name.
        $peon = User::where('email', 'peon.nuevo@campo.com')->firstOrFail();
        $this->assertSame('Peón Nuevo', $peon->name);
        $this->assertEmployeeOf($peon, 'Peón', 'Nuevo', '+54 9 11 4444-0000');

        // Name, last name and phone are mandatory.
        $this->as($this->user, 'POST', '/company/members', [
            'first_name' => 'Sin', 'email' => 'sin.telefono@campo.com', 'password' => 'inicial123', 'role' => 'FOREMAN',
        ])->assertStatus(422)->assertJsonValidationErrors(['last_name', 'phone']);

        // actingAs() above left the sanctum guard as default; a real login runs on the web guard.
        $this->app['auth']->shouldUse('web');

        $token = $this->postJson($this->url('/login'), ['email' => 'peon.nuevo@campo.com', 'password' => 'inicial123'])
            ->assertOk()
            ->assertJsonPath('user.must_change_password', true)
            ->json('access_token');

        // Forget the acting user: the next request authenticates with the new member's own token.
        $this->app['auth']->forgetGuards();

        $this->withToken($token)->postJson($this->url('/me/password'), [
            'current_password' => 'inicial123', 'password' => 'propia456', 'password_confirmation' => 'propia456',
        ])->assertNoContent();

        $this->assertFalse((bool) User::where('email', 'peon.nuevo@campo.com')->value('must_change_password'));

        // An address that already has an account is invited, never given a password by someone else.
        $this->as($this->user, 'POST', '/company/members', [
            'first_name' => 'Otra', 'last_name' => 'Vez', 'phone' => '1', 'email' => $this->admin->email, 'password' => 'inicial123', 'role' => 'FOREMAN',
        ])->assertStatus(422);
    }

    public function test_the_administrator_works_below_their_rank(): void
    {
        $ownerMembership = $this->membershipOf($this->user);
        $foremanMembership = $this->membershipOf($this->foreman);

        $this->as($this->admin, 'PATCH', "/company/members/{$ownerMembership}/role", ['role' => 'FOREMAN'])->assertStatus(422);
        $this->as($this->admin, 'PATCH', "/company/members/{$foremanMembership}/role", ['role' => 'ADMIN'])->assertStatus(422);
        $this->as($this->admin, 'DELETE', "/company/members/{$ownerMembership}")->assertStatus(422);
        $this->as($this->admin, 'PATCH', '/company/members/' . $this->membershipOf($this->admin) . '/role', ['role' => 'FOREMAN'])
            ->assertStatus(422);

        $this->as($this->user, 'PATCH', "/company/members/{$foremanMembership}/role", ['role' => 'ADMIN'])
            ->assertOk()
            ->assertJsonPath('role.code', 'ADMIN');
    }

    public function test_a_single_grant_opens_one_door_until_it_is_revoked(): void
    {
        $membership = $this->membershipOf($this->foreman);
        $this->as($this->foreman, 'GET', '/exit-orders/animals')->assertForbidden();

        $grant = $this->as($this->admin, 'POST', "/company/members/{$membership}/permissions", [
            'permission' => 'commercial.sales.view',
            'reason' => 'Revisa las ventas del mes',
            'expires_at' => now()->addWeek()->toDateString(),
        ])->assertStatus(201)->json('grants.0');

        $this->assertSame('commercial.sales.view', $grant['code']);
        $this->assertSame($this->admin->name, $grant['granted_by']);
        $this->as($this->foreman, 'GET', '/exit-orders/animals')->assertOk();

        $this->as($this->admin, 'POST', "/company/members/{$membership}/permissions", ['permission' => 'commercial.sales.view'])
            ->assertStatus(422);
        $this->as($this->admin, 'POST', "/company/members/{$membership}/permissions", ['permission' => 'settings.users.manage'])
            ->assertStatus(422);
        $this->as($this->admin, 'POST', "/company/members/{$membership}/permissions", ['permission' => 'herd.orders.view'])
            ->assertStatus(422);

        $this->as($this->admin, 'DELETE', "/company/members/{$membership}/permissions/{$grant['id']}")
            ->assertOk()
            ->assertJsonCount(0, 'grants');
        $this->as($this->foreman, 'GET', '/exit-orders/animals')->assertForbidden();
    }

    public function test_an_invitation_by_mail_creates_the_membership_with_its_role(): void
    {
        Mail::fake();

        $invited = $this->as($this->user, 'POST', '/company/invitations', ['email' => 'capataz@campo.com', 'role' => 'FOREMAN'])
            ->assertStatus(201)
            ->assertJsonPath('mail_sent', true);

        Mail::assertSent(MemberInvitationMail::class, fn (MemberInvitationMail $mail) => $mail->hasTo('capataz@campo.com'));
        $this->assertCount(1, $this->as($this->user, 'GET', '/company/members')->json('invitations'));

        $token = basename((string) $invited->json('accept_url'));

        $this->getJson($this->url("/invitations/{$token}"))
            ->assertOk()
            ->assertJsonPath('data.kind', 'member')
            ->assertJsonPath('data.role_name', 'Encargado');

        // A member's invitation asks for the person: without it nothing is accepted.
        $this->postJson($this->url("/invitations/{$token}/accept"), [
            'password' => 'secreta123', 'password_confirmation' => 'secreta123',
        ])->assertStatus(422);

        $this->postJson($this->url("/invitations/{$token}/accept"), [
            'first_name' => 'Ramón', 'last_name' => 'Capataz', 'phone' => '+54 9 11 4444-0001',
            'password' => 'secreta123', 'password_confirmation' => 'secreta123',
        ])->assertOk();

        $capataz = User::where('email', 'capataz@campo.com')->firstOrFail();
        $this->assertSame('Ramón Capataz', $capataz->name);
        $this->assertEmployeeOf($capataz, 'Ramón', 'Capataz', '+54 9 11 4444-0001');
        $this->assertSame('FOREMAN', $this->roleOf($capataz));
        $this->assertFalse((bool) $capataz->must_change_password);
        $this->assertCount(0, $this->as($this->user, 'GET', '/company/members')->json('invitations'));
    }

    public function test_removing_a_member_closes_the_company_to_them(): void
    {
        $this->as($this->user, 'DELETE', '/company/members/' . $this->membershipOf($this->foreman))->assertNoContent();

        $this->as($this->foreman, 'GET', '/exit-orders')->assertForbidden();
        $this->assertTrue(User::whereKey($this->foreman->id)->exists());
    }

    private function assertEmployeeOf(User $user, string $firstName, string $lastName, string $phone): void
    {
        $employee = DB::table('company_user')
            ->join('employees', 'employees.id', '=', 'company_user.employee_id')
            ->where('company_user.user_id', $user->id)
            ->where('company_user.company_id', $this->company->id)
            ->first(['employees.company_id', 'employees.first_name', 'employees.last_name', 'employees.phone']);

        $this->assertNotNull($employee, 'the access is not linked to an employee');
        $this->assertSame((int) $this->company->id, (int) $employee->company_id);
        $this->assertSame([$firstName, $lastName, $phone], [$employee->first_name, $employee->last_name, $employee->phone]);
    }

    private function member(string $prefix, SystemRole $role): User
    {
        $user = User::create([
            'name' => ucfirst($prefix) . ' de prueba',
            'email' => $prefix . '-' . uniqid() . '@prueba.com',
            'password' => bcrypt('secret123'),
        ]);
        $this->linkUserToCompany($user, (int) $this->company->id, $role);

        return $user;
    }

    private function membershipOf(User $user): int
    {
        return (int) DB::table('company_user')->where('user_id', $user->id)->where('company_id', $this->company->id)->value('id');
    }

    private function roleOf(User $user): ?string
    {
        return DB::table('company_user')
            ->join('roles', 'roles.id', '=', 'company_user.role_id')
            ->where('company_user.user_id', $user->id)
            ->where('company_user.company_id', $this->company->id)
            ->value('roles.code');
    }

    private function as(User $user, string $method, string $path, array $payload = []): TestResponse
    {
        return $this->actingAs($user, 'sanctum')
            ->withHeader('X-Company-ID', (string) $this->company->id)
            ->json($method, $this->url($path), $payload);
    }
}

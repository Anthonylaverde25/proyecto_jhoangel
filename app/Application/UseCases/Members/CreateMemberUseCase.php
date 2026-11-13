<?php

declare(strict_types=1);

namespace App\Application\UseCases\Members;

use App\Application\Services\Members\MemberGuard;
use App\Core\Access\MembershipRules;
use App\Core\Entities\MembershipEntity;
use App\Core\Enums\SystemRole;
use App\Core\Exceptions\MembershipDomainException;
use App\Core\Interfaces\IEmployeeRepository;
use App\Core\Interfaces\IMembershipRepository;
use App\Core\Interfaces\IUserInvitationRepository;
use App\Core\ValueObjects\NewEmployeeData;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * An account created by the owner or the administrator with an initial password, for someone who
 * will not accept an invitation by mail. The password is provisional: its holder replaces it on
 * first sign-in. An address that already has an account is invited instead, so nobody sets the
 * password of an existing person.
 *
 * The account comes with its employee: the person is registered on the company's staff and the
 * access is linked to it, in the same transaction.
 */
final class CreateMemberUseCase
{
    public function __construct(
        private readonly MemberGuard $guard,
        private readonly IMembershipRepository $memberships,
        private readonly IUserInvitationRepository $invitations,
        private readonly IEmployeeRepository $employees,
    ) {
    }

    public function __invoke(NewEmployeeData $person, string $email, string $password, SystemRole $role): MembershipEntity
    {
        $actor = $this->guard->actor();
        MembershipRules::assertCanAssign($actor->role, $role);
        $email = Str::lower(trim($email));

        $existing = User::where('email', $email)->first();
        if ($existing !== null) {
            throw new MembershipDomainException(
                $this->memberships->findByUser((int) $existing->id, $actor->companyId) !== null
                    ? 'Esa persona ya es miembro de la empresa.'
                    : 'Ese correo ya tiene cuenta en el sistema: invitalo para que acepte el acceso con su propia clave.'
            );
        }

        return DB::transaction(function () use ($actor, $person, $email, $password, $role): MembershipEntity {
            $user = User::create([
                'name' => $person->fullName(),
                'email' => $email,
                'password' => Hash::make($password),
                'must_change_password' => true,
            ]);

            $this->invitations->revokePendingMember($email, $actor->companyId);
            $employeeId = $this->employees->create($actor->companyId, $person);
            $id = $this->memberships->add($actor->companyId, (int) $user->id, $role, $employeeId);

            return $this->memberships->find($id, $actor->companyId);
        });
    }
}

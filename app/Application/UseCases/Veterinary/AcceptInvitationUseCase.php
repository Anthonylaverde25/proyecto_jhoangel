<?php

declare(strict_types=1);

namespace App\Application\UseCases\Veterinary;

use App\Core\Enums\SystemRole;
use App\Infrastructure\Access\RoleIds;
use App\Core\Exceptions\MembershipDomainException;
use App\Core\Exceptions\VeterinaryDomainException;
use App\Core\Interfaces\IEmployeeRepository;
use App\Core\Interfaces\IUserInvitationRepository;
use App\Core\ValueObjects\NewEmployeeData;
use App\Models\User;
use App\Models\Veterinarian;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * ADR-33: the invited person chooses their own password, and the producer never learns it.
 * The invitation is a veterinarian's (portal role, linked to their professional card) or a
 * member's (the role offered in "Usuarios y permisos").
 *
 * If the address already belongs to a user — the same veterinarian working for a second producer
 * — the invitation LINKS rather than duplicating: it adds the role on the new company over the
 * existing pivot. Duplicating the person would split their history in two.
 *
 * A member joins the company's staff: accepting creates their employee there (name and phone are
 * required) and links the new access to it. A veterinarian is external and gets no employee.
 */
final class AcceptInvitationUseCase
{
    public function __construct(
        private readonly IUserInvitationRepository $invitations,
        private readonly IEmployeeRepository $employees,
    ) {
    }

    /**
     * @throws VeterinaryDomainException
     */
    public function __invoke(string $plainToken, string $name, string $password, ?NewEmployeeData $person = null): User
    {
        $invitation = $this->invitations->findByPlainToken($plainToken);

        if ($invitation === null || !$invitation->isUsable()) {
            throw VeterinaryDomainException::invitationNotUsable();
        }

        if ($invitation->isMemberInvitation() && $person === null) {
            throw new MembershipDomainException('Nombre, apellido y teléfono son obligatorios.');
        }

        return DB::transaction(function () use ($invitation, $name, $password, $person): User {
            $user = User::where('email', $invitation->getEmail())->first();

            if ($user === null) {
                $fallbackName = $invitation->isMemberInvitation()
                    ? strstr($invitation->getEmail(), '@', true)
                    : ($invitation->getVeterinarianName() ?? 'Profesional');

                $user = User::create([
                    'name' => $person?->fullName() ?? (trim($name) !== '' ? trim($name) : (string) $fallbackName),
                    'email' => $invitation->getEmail(),
                    'password' => Hash::make($password),
                ]);
            }

            $alreadyLinked = DB::table('company_user')
                ->where('company_id', $invitation->getCompanyId())
                ->where('user_id', $user->id)
                ->exists();

            if ($invitation->isMemberInvitation()) {
                // A member invitation never changes an access that already exists (it may have been
                // created by hand meanwhile): the role is decided in "Usuarios y permisos".
                if (!$alreadyLinked) {
                    DB::table('company_user')->insert([
                        'company_id' => $invitation->getCompanyId(),
                        'user_id' => $user->id,
                        'employee_id' => $this->employees->create($invitation->getCompanyId(), $person),
                        'role_id' => RoleIds::of($invitation->getRole()),
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }
            } else {
                // ADR-7: the portal role lives on the company pivot, so the same person can hold it
                // in more than one establishment.
                if ($alreadyLinked) {
                    DB::table('company_user')
                        ->where('company_id', $invitation->getCompanyId())
                        ->where('user_id', $user->id)
                        ->update(['role_id' => RoleIds::of(SystemRole::VETERINARIAN), 'updated_at' => now()]);
                } else {
                    DB::table('company_user')->insert([
                        'company_id' => $invitation->getCompanyId(),
                        'user_id' => $user->id,
                        'role_id' => RoleIds::of(SystemRole::VETERINARIAN),
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }

                Veterinarian::withoutGlobalScopes()
                    ->where('id', $invitation->getVeterinarianId())
                    ->update(['user_id' => $user->id]);
            }

            $this->invitations->markAccepted((int) $invitation->getId(), (int) $user->id);

            return $user;
        });
    }
}

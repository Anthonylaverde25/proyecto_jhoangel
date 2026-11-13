<?php

declare(strict_types=1);

namespace App\Application\UseCases\Members;

use App\Application\Services\Members\MemberGuard;
use App\Application\Services\Members\MemberInvitationMailer;
use App\Core\Access\MembershipRules;
use App\Core\Entities\UserInvitationEntity;
use App\Core\Enums\SystemRole;
use App\Core\Exceptions\MembershipDomainException;
use App\Core\Interfaces\IMembershipRepository;
use App\Core\Interfaces\IUserInvitationRepository;
use App\Models\User;
use DateTimeImmutable;
use Illuminate\Support\Str;

/**
 * Invites an address with a role: the person chooses their own password when accepting, or adds
 * the company to the account they already have. The link is mailed and also returned once, so it
 * can be shared by hand if the mail does not arrive.
 */
final class InviteMemberUseCase
{
    public function __construct(
        private readonly MemberGuard $guard,
        private readonly IMembershipRepository $memberships,
        private readonly IUserInvitationRepository $invitations,
        private readonly MemberInvitationMailer $mailer,
    ) {
    }

    /** @return array{invitation: UserInvitationEntity, accept_url: string, mail: array{sent: bool, error: ?string}} */
    public function __invoke(string $email, SystemRole $role): array
    {
        $actor = $this->guard->actor();
        MembershipRules::assertCanAssign($actor->role, $role);
        $email = Str::lower(trim($email));

        $existing = User::where('email', $email)->first();
        if ($existing !== null && $this->memberships->findByUser((int) $existing->id, $actor->companyId) !== null) {
            throw new MembershipDomainException('Esa persona ya es miembro de la empresa.');
        }

        // One live invitation per address and company: two links would be two secrets for the same door.
        $this->invitations->revokePendingMember($email, $actor->companyId);

        $plainToken = Str::random(48);
        $ttlDays = (int) config('livestock.veterinary_portal.invitation_ttl_days', 7);

        $invitation = $this->invitations->save(
            new UserInvitationEntity(
                id: null,
                companyId: $actor->companyId,
                veterinarianId: null,
                email: $email,
                expiresAt: new DateTimeImmutable("+{$ttlDays} days"),
                plainToken: $plainToken,
                role: $role,
            ),
            hash('sha256', $plainToken),
            $actor->userId
        );

        $acceptUrl = rtrim((string) config('app.frontend_url', config('app.url')), '/') . '/invitacion/' . $plainToken;
        $inviter = (string) (User::find($actor->userId)?->name ?? 'El establecimiento');

        return [
            'invitation' => $invitation,
            'accept_url' => $acceptUrl,
            'mail' => $this->mailer->send($invitation, $acceptUrl, $inviter),
        ];
    }
}

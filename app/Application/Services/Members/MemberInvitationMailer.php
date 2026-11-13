<?php

declare(strict_types=1);

namespace App\Application\Services\Members;

use App\Core\Entities\UserInvitationEntity;
use App\Mail\MemberInvitationMail;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Sends a member invitation through the configured mailer (Gmail SMTP in development). A failed
 * delivery never undoes the invitation: the link stays on screen to be shared by hand.
 */
final class MemberInvitationMailer
{
    /** @return array{sent: bool, error: ?string} */
    public function send(UserInvitationEntity $invitation, string $acceptUrl, string $invitedBy): array
    {
        try {
            Mail::to($invitation->getEmail())->send(new MemberInvitationMail(
                companyName: (string) ($invitation->getCompanyName() ?? 'el establecimiento'),
                roleName: (string) $invitation->getRole()?->label(),
                invitedBy: $invitedBy,
                acceptUrl: $acceptUrl,
                expiresAt: $invitation->getExpiresAt()->format('d/m/Y H:i'),
            ));

            return ['sent' => true, 'error' => null];
        } catch (Throwable $e) {
            Log::warning('No se pudo enviar la invitación de miembro por correo.', [
                'invitation_id' => $invitation->getId(),
                'error' => $e->getMessage(),
            ]);

            return ['sent' => false, 'error' => 'No se pudo enviar el correo. Copiá el enlace y compartilo por otro medio.'];
        }
    }
}

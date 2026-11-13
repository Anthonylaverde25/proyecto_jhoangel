<?php

declare(strict_types=1);

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Invites a person to a company with a role. The link carries the only plaintext of the token:
 * if this mail fails, the administrator copies the link from the screen or issues a new one.
 */
class MemberInvitationMail extends Mailable
{
    use Queueable;
    use SerializesModels;

    public function __construct(
        public readonly string $companyName,
        public readonly string $roleName,
        public readonly string $invitedBy,
        public readonly string $acceptUrl,
        public readonly string $expiresAt,
    ) {
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: "Invitación a {$this->companyName}");
    }

    public function content(): Content
    {
        return new Content(markdown: 'emails.member-invitation');
    }
}

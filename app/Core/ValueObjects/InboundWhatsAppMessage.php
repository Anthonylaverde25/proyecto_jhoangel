<?php

declare(strict_types=1);

namespace App\Core\ValueObjects;

/**
 * One inbound WhatsApp message as the channel understands it, taken from Meta's webhook payload.
 *
 * kind: text | audio | image (ear tag photo) | button (Confirmar / Cancelar) | list (company choice) | unsupported.
 * For a button or a list reply, `body` is the tapped title and `choiceId` its id.
 */
final class InboundWhatsAppMessage
{
    public const KIND_TEXT = 'text';
    public const KIND_AUDIO = 'audio';
    public const KIND_IMAGE = 'image';
    public const KIND_BUTTON = 'button';
    public const KIND_LIST = 'list';
    public const KIND_UNSUPPORTED = 'unsupported';

    public function __construct(
        public readonly string $waId,
        public readonly string $wamid,
        public readonly string $kind,
        public readonly ?string $body = null,
        public readonly ?string $choiceId = null,
        public readonly ?string $profileName = null,
        public readonly ?int $sentAt = null,
    ) {
    }
}

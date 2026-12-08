<?php

declare(strict_types=1);

namespace App\Core\Services;

/**
 * Whether the reply to a confirmation message confirms it: the Confirmar button, or a short and plain
 * yes typed or said in a voice note ("sí", "dale", "ok", "confirmo"). Anything longer ("sí, pero la
 * 1007 era hembra") is not a yes: the assistant checks it again with the correction.
 *
 * It only means something as the immediate reply to the button message: the pending write is taken
 * from that message alone, so a "sí" ten messages later finds nothing to run.
 */
final class WhatsAppConfirmationReply
{
    private const BUTTON = 'button';

    private const NO = '/^(no|nop|cancelar|cancela|cancelo|no,? cancela(r)?)$/u';

    private const YES = '/^(si|sii+|dale|ok|oka|okey|okay|listo|de una|correcto|confirm(ar|o|a|ado)|si,? ?(dale|confirm(o|ar|a)|correcto))$/u';

    public static function confirms(string $kind, ?string $body): bool
    {
        $text = self::plain((string) $body);

        if ($kind === self::BUTTON) {
            return $text === 'confirmar';
        }

        return preg_match(self::YES, $text) === 1;
    }

    /**
     * Whether the reply cancels it: the Cancelar button or a plain no. Anything longer ("no, mandalo a Torada")
     * is a change, and the assistant may propose the corrected write.
     */
    public static function cancels(?string $body): bool
    {
        return preg_match(self::NO, self::plain((string) $body)) === 1;
    }

    /** Lowercase, without accents, punctuation or emoji; inner spaces collapsed. */
    private static function plain(string $text): string
    {
        $text = mb_strtolower(trim($text));
        $text = strtr($text, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u']);
        $text = (string) preg_replace('/[^\p{L}\p{N}, ]+/u', '', $text);
        $text = (string) preg_replace('/\s+/u', ' ', $text);

        return trim($text, ' ,');
    }
}

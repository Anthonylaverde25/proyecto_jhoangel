<?php

declare(strict_types=1);

namespace App\Core\Exceptions;

use RuntimeException;

/**
 * Domain-level rejection of an inbound voice note (exceeds max duration/size or unsupported format).
 */
final class AudioTranscriptionException extends RuntimeException
{
    public static function tooLarge(string $detail = ''): self
    {
        return new self(
            $detail !== ''
                ? $detail
                : 'Las notas de voz pueden durar hasta 2 minutos (16 MB máximo).'
        );
    }

    public static function unsupportedFormat(string $detail = ''): self
    {
        return new self(
            $detail !== ''
                ? $detail
                : 'El formato de audio no es compatible. Enviá una nota de voz de WhatsApp o escribí el mensaje.'
        );
    }
}

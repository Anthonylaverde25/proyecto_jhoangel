<?php

declare(strict_types=1);

namespace App\Core\ValueObjects;

/** Short-lived permit for the browser to stream one dictation to the speech-to-text provider. */
final readonly class LiveTranscriptionSession
{
    public function __construct(
        public string $clientSecret,
        public int $expiresAt,
        public string $url,
        public int $sampleRate,
        public string $provider,
        public string $model,
    ) {
    }
}

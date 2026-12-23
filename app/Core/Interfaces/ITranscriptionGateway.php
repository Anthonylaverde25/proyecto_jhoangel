<?php

declare(strict_types=1);

namespace App\Core\Interfaces;

use App\Core\Exceptions\AssistantUnavailableException;
use App\Core\Exceptions\AudioTranscriptionException;

/**
 * Speech-to-text gateway for recorded audio: WhatsApp voice notes (plan v2, Part 04 §5) and the
 * backup of the web dictation.
 */
interface ITranscriptionGateway
{
    /**
     * @param list<string> $vocabulary Domain and company/batch terms to guide transcription
     * @return array{text: string, duration_seconds: ?int, provider: string, model: string}
     *
     * @throws AudioTranscriptionException when the audio is too long/large (413) or unsupported (415)
     * @throws AssistantUnavailableException when ai-agent or the upstream provider is unavailable
     */
    public function transcribe(string $audioBytes, string $mimeType, array $vocabulary = []): array;
}

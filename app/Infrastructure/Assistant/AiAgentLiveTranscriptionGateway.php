<?php

declare(strict_types=1);

namespace App\Infrastructure\Assistant;

use App\Core\Exceptions\AssistantUnavailableException;
use App\Core\Interfaces\ILiveTranscriptionGateway;
use App\Core\ValueObjects\LiveTranscriptionSession;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Calls ai-agent's live dictation endpoint (POST /api/v1/transcriptions/live-session).
 */
final class AiAgentLiveTranscriptionGateway implements ILiveTranscriptionGateway
{
    /** The person is already talking: past this the recording is transcribed at the end instead. */
    private const TIMEOUT_SECONDS = 15;

    public function openSession(array $vocabulary): LiveTranscriptionSession
    {
        $baseUrl = rtrim((string) config('services.ai_agent.url'), '/');

        try {
            $response = Http::acceptJson()
                ->timeout(self::TIMEOUT_SECONDS)
                ->connectTimeout(5)
                ->post("{$baseUrl}/api/v1/transcriptions/live-session", ['vocabulary' => $vocabulary]);
        } catch (ConnectionException $e) {
            Log::error('[AiAgentLiveTranscriptionGateway] ai-agent unreachable', ['error' => $e->getMessage()]);

            throw AssistantUnavailableException::unreachable();
        }

        $secret = $response->json('client_secret');
        if ($response->failed() || !is_string($secret) || $secret === '') {
            Log::error('[AiAgentLiveTranscriptionGateway] live session failed', ['status' => $response->status()]);

            throw AssistantUnavailableException::failed('El dictado en vivo no está disponible.');
        }

        return new LiveTranscriptionSession(
            clientSecret: $secret,
            expiresAt: (int) $response->json('expires_at'),
            url: (string) $response->json('url'),
            sampleRate: (int) $response->json('sample_rate'),
            provider: (string) $response->json('provider'),
            model: (string) $response->json('model'),
        );
    }
}

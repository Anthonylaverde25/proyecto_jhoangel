<?php

declare(strict_types=1);

namespace App\Infrastructure\Assistant;

use App\Core\Exceptions\AssistantUnavailableException;
use App\Core\Exceptions\AudioTranscriptionException;
use App\Core\Interfaces\ITranscriptionGateway;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Calls ai-agent's voice transcription endpoint (POST /api/v1/transcriptions).
 */
final class AiAgentTranscriptionGateway implements ITranscriptionGateway
{
    public function transcribe(string $audioBytes, string $mimeType, array $vocabulary = []): array
    {
        $baseUrl = rtrim((string) config('services.ai_agent.url'), '/');
        $timeout = (int) config('services.ai_agent.assistant_timeout', 120);
        $cleanMime = trim(explode(';', $mimeType)[0]) ?: 'audio/ogg';

        try {
            $response = Http::acceptJson()
                ->timeout($timeout)
                ->connectTimeout(5)
                ->attach('file', $audioBytes, 'voice_note.ogg', ['Content-Type' => $cleanMime])
                ->post("{$baseUrl}/api/v1/transcriptions", [
                    'vocabulary' => implode(', ', array_filter(array_map('trim', $vocabulary))),
                ]);
        } catch (ConnectionException $e) {
            Log::error('[AiAgentTranscriptionGateway] ai-agent unreachable', [
                'error' => $e->getMessage(),
            ]);

            throw AssistantUnavailableException::unreachable();
        }

        if ($response->status() === 413) {
            throw AudioTranscriptionException::tooLarge();
        }

        if ($response->status() === 415) {
            throw AudioTranscriptionException::unsupportedFormat();
        }

        if ($response->failed()) {
            Log::error('[AiAgentTranscriptionGateway] ai-agent transcription failed', [
                'status' => $response->status(),
            ]);
            $detail = $response->json('detail');

            throw AssistantUnavailableException::failed(is_string($detail) ? $detail : '');
        }

        $data = (array) $response->json();

        return [
            'text' => isset($data['text']) && is_string($data['text']) ? trim($data['text']) : '',
            'duration_seconds' => isset($data['duration_seconds']) && is_numeric($data['duration_seconds'])
                ? (int) $data['duration_seconds']
                : null,
            'provider' => isset($data['provider']) && is_string($data['provider']) ? $data['provider'] : 'openai',
            'model' => isset($data['model']) && is_string($data['model']) ? $data['model'] : 'whisper-1',
        ];
    }
}

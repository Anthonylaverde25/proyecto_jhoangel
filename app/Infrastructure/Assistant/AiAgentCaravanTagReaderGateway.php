<?php

declare(strict_types=1);

namespace App\Infrastructure\Assistant;

use App\Core\Exceptions\AssistantUnavailableException;
use App\Core\Interfaces\ICaravanTagReaderGateway;
use App\Core\ValueObjects\CaravanTagRead;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Calls ai-agent's ear tag reader (POST /api/v1/caravan-tags/read).
 */
final class AiAgentCaravanTagReaderGateway implements ICaravanTagReaderGateway
{
    public function read(string $imageBytes, string $mimeType): CaravanTagRead
    {
        $baseUrl = rtrim((string) config('services.ai_agent.url'), '/');
        $timeout = (int) config('services.ai_agent.assistant_timeout', 120);
        $cleanMime = strtolower(trim(explode(';', $mimeType)[0])) ?: 'image/jpeg';

        try {
            $response = Http::acceptJson()
                ->timeout($timeout)
                ->connectTimeout(5)
                ->attach('file', $imageBytes, 'caravan_tag', ['Content-Type' => $cleanMime])
                ->post("{$baseUrl}/api/v1/caravan-tags/read");
        } catch (ConnectionException $e) {
            Log::error('[AiAgentCaravanTagReaderGateway] ai-agent unreachable', ['error' => $e->getMessage()]);

            throw AssistantUnavailableException::unreachable();
        }

        if ($response->failed()) {
            Log::error('[AiAgentCaravanTagReaderGateway] ear tag read failed', ['status' => $response->status()]);
            $detail = $response->json('detail');

            throw AssistantUnavailableException::failed(is_string($detail) ? $detail : '');
        }

        $data = (array) $response->json();
        $identification = isset($data['identification']) && is_string($data['identification'])
            ? trim($data['identification'])
            : null;
        $alternatives = array_values(array_filter(
            array_map(static fn ($a): string => is_string($a) ? trim($a) : '', (array) ($data['alternatives'] ?? [])),
            static fn (string $a): bool => $a !== ''
        ));

        return new CaravanTagRead(
            isEarTag: (bool) ($data['is_ear_tag'] ?? false),
            identification: $identification !== '' ? $identification : null,
            alternatives: $alternatives,
            confidence: is_numeric($data['confidence'] ?? null) ? (float) $data['confidence'] : 0.0,
        );
    }
}

<?php

declare(strict_types=1);

namespace App\Infrastructure\Assistant;

use App\Core\Exceptions\AssistantUnavailableException;
use App\Core\Interfaces\IWhatsAppAssistantGateway;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Calls ai-agent's WhatsApp channel endpoint (POST /api/v1/assistant/whatsapp-turn).
 */
final class AiAgentWhatsAppAssistantGateway implements IWhatsAppAssistantGateway
{
    public function turn(
        string $token,
        string $tenantHost,
        int $companyId,
        string $companyName,
        array $messages,
        string $appBaseUrl,
        ?array $confirmedAction = null
    ): array {
        $baseUrl = rtrim((string) config('services.ai_agent.url'), '/');
        $timeout = (int) config('services.ai_agent.assistant_timeout', 120);

        try {
            $response = Http::acceptJson()
                ->timeout($timeout)
                ->connectTimeout(5)
                ->post("{$baseUrl}/api/v1/assistant/whatsapp-turn", [
                    'context' => [
                        'token' => $token,
                        'tenant_host' => $tenantHost,
                        'company_id' => $companyId,
                    ],
                    'company_name' => $companyName,
                    'messages' => $messages,
                    'app_base_url' => $appBaseUrl,
                    'confirmed_action' => $confirmedAction,
                ]);
        } catch (ConnectionException $e) {
            Log::error('[AiAgentWhatsAppAssistantGateway] ai-agent unreachable', [
                'error' => $e->getMessage(),
            ]);

            throw AssistantUnavailableException::unreachable();
        }

        if ($response->failed()) {
            // Never log the request body: it carries the turn token and user messages.
            Log::error('[AiAgentWhatsAppAssistantGateway] ai-agent returned an error', [
                'status' => $response->status(),
            ]);
            $detail = $response->json('detail');

            throw AssistantUnavailableException::failed(is_string($detail) ? $detail : '');
        }

        $data = (array) $response->json();

        $toolsUsed = [];
        if (is_array($data['tools_used'] ?? null)) {
            foreach ($data['tools_used'] as $tool) {
                if (is_string($tool)) {
                    $toolsUsed[] = $tool;
                }
            }
        }

        return [
            'text' => isset($data['text']) && is_string($data['text']) ? $data['text'] : '',
            'confirmation' => isset($data['confirmation']) && is_string($data['confirmation']) && $data['confirmation'] !== ''
                ? $data['confirmation']
                : null,
            // Opaque to api-laravel: kept with the button message and sent back on Confirmar as it came.
            'pending_action' => is_array($data['pending_action'] ?? null) && $data['pending_action'] !== [] ? $data['pending_action'] : null,
            'choice' => $this->choice($data['choice'] ?? null),
            'tools_used' => $toolsUsed,
            'grounded' => (bool) ($data['grounded'] ?? false),
        ];
    }

    /**
     * A question with two or three options, as WhatsApp reply buttons allow; anything else is dropped.
     *
     * @return array{question: string, options: list<string>}|null
     */
    private function choice(mixed $raw): ?array
    {
        if (!is_array($raw) || !is_string($raw['question'] ?? null) || trim($raw['question']) === '' || !is_array($raw['options'] ?? null)) {
            return null;
        }
        $options = [];
        foreach ($raw['options'] as $option) {
            if (is_string($option) && trim($option) !== '') {
                $options[] = mb_substr(trim($option), 0, 20);
            }
        }

        return count($options) >= 2 ? ['question' => trim($raw['question']), 'options' => array_slice($options, 0, 3)] : null;
    }
}

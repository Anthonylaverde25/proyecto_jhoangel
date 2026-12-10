<?php

declare(strict_types=1);

namespace App\Infrastructure\WhatsApp;

use App\Core\Interfaces\IWhatsAppGateway;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Outbound client for Meta's WhatsApp Cloud API (plan v2, Part 01 §5 & Part 03).
 *
 * Message bodies and tokens are never written to logs.
 */
final class MetaCloudApiWhatsAppGateway implements IWhatsAppGateway
{
    private const MAX_BUTTONS = 3;
    private const MAX_BUTTON_TITLE_LENGTH = 20;
    private const MAX_LIST_ROWS = 10;
    private const MAX_ROW_TITLE_LENGTH = 24;

    public function sendText(string $to, string $body): ?string
    {
        return $this->sendMessage([
            'messaging_product' => 'whatsapp',
            'recipient_type' => 'individual',
            'to' => $to,
            'type' => 'text',
            'text' => [
                'preview_url' => false,
                'body' => $body,
            ],
        ]);
    }

    public function sendButtons(string $to, string $body, array $buttons): ?string
    {
        $formattedButtons = [];
        foreach (array_slice($buttons, 0, self::MAX_BUTTONS, true) as $id => $title) {
            $formattedButtons[] = [
                'type' => 'reply',
                'reply' => [
                    'id' => (string) $id,
                    'title' => mb_substr((string) $title, 0, self::MAX_BUTTON_TITLE_LENGTH),
                ],
            ];
        }

        return $this->sendMessage([
            'messaging_product' => 'whatsapp',
            'recipient_type' => 'individual',
            'to' => $to,
            'type' => 'interactive',
            'interactive' => [
                'type' => 'button',
                'body' => ['text' => $body],
                'action' => [
                    'buttons' => $formattedButtons,
                ],
            ],
        ]);
    }

    public function sendTemplate(string $to, string $name, string $language, array $bodyParameters, array $quickReplyPayloads): ?string
    {
        $components = [[
            'type' => 'body',
            'parameters' => array_map(static fn (string $text): array => ['type' => 'text', 'text' => $text], $bodyParameters),
        ]];
        foreach (array_values($quickReplyPayloads) as $index => $payload) {
            $components[] = [
                'type' => 'button',
                'sub_type' => 'quick_reply',
                'index' => (string) $index,
                'parameters' => [['type' => 'payload', 'payload' => $payload]],
            ];
        }

        return $this->sendMessage([
            'messaging_product' => 'whatsapp',
            'recipient_type' => 'individual',
            'to' => $to,
            'type' => 'template',
            'template' => [
                'name' => $name,
                'language' => ['code' => $language],
                'components' => $components,
            ],
        ]);
    }

    public function sendList(string $to, string $body, string $buttonLabel, array $rows): ?string
    {
        $formattedRows = [];
        foreach (array_slice($rows, 0, self::MAX_LIST_ROWS, true) as $id => $title) {
            $formattedRows[] = [
                'id' => (string) $id,
                'title' => mb_substr((string) $title, 0, self::MAX_ROW_TITLE_LENGTH),
            ];
        }

        return $this->sendMessage([
            'messaging_product' => 'whatsapp',
            'recipient_type' => 'individual',
            'to' => $to,
            'type' => 'interactive',
            'interactive' => [
                'type' => 'list',
                'body' => ['text' => $body],
                'action' => [
                    'button' => mb_substr($buttonLabel, 0, self::MAX_BUTTON_TITLE_LENGTH),
                    'sections' => [
                        [
                            'title' => 'Empresas',
                            'rows' => $formattedRows,
                        ],
                    ],
                ],
            ],
        ]);
    }

    public function markReadAndTyping(string $wamid): void
    {
        $endpoint = $this->messagesEndpoint();
        $token = (string) config('whatsapp.access_token', '');

        if ($endpoint === null || $token === '' || $wamid === '') {
            return;
        }

        try {
            Http::withToken($token)
                ->acceptJson()
                ->timeout((int) config('whatsapp.timeout', 15))
                ->post($endpoint, [
                    'messaging_product' => 'whatsapp',
                    'status' => 'read',
                    'message_id' => $wamid,
                    'typing_indicator' => [
                        'type' => 'text',
                    ],
                ]);
        } catch (ConnectionException) {
            // Typing indicator is best-effort.
        }
    }

    public function downloadMedia(string $mediaId): ?array
    {
        $token = (string) config('whatsapp.access_token', '');
        $mediaId = trim($mediaId);

        if ($token === '' || $mediaId === '') {
            Log::error('[MetaCloudApiWhatsAppGateway] Missing access_token or mediaId for download');

            return null;
        }

        $baseUrl = rtrim((string) config('whatsapp.graph_url', 'https://graph.facebook.com'), '/');
        $version = trim((string) config('whatsapp.graph_version', 'v25.0'), '/');
        $timeout = (int) config('whatsapp.timeout', 15);

        try {
            $metaResponse = Http::withToken($token)
                ->acceptJson()
                ->timeout($timeout)
                ->get("{$baseUrl}/{$version}/{$mediaId}");
        } catch (ConnectionException $e) {
            Log::error('[MetaCloudApiWhatsAppGateway] Failed to fetch media metadata', [
                'error' => $e->getMessage(),
            ]);

            return null;
        }

        if ($metaResponse->failed()) {
            Log::error('[MetaCloudApiWhatsAppGateway] Graph API rejected media lookup', [
                'status' => $metaResponse->status(),
                'error_code' => $metaResponse->json('error.code'),
            ]);

            return null;
        }

        $downloadUrl = (string) ($metaResponse->json('url') ?? '');
        $mimeType = (string) ($metaResponse->json('mime_type') ?? 'audio/ogg');
        $fileSize = $metaResponse->json('file_size');
        $parsedSize = is_numeric($fileSize) ? (int) $fileSize : null;

        if ($downloadUrl === '') {
            return null;
        }

        if ($parsedSize !== null && $parsedSize > 16 * 1024 * 1024) {
            return [
                'bytes' => '',
                'mime_type' => $mimeType,
                'file_size' => $parsedSize,
            ];
        }

        try {
            $binaryResponse = Http::withToken($token)
                ->timeout(max($timeout, 30))
                ->get($downloadUrl);
        } catch (ConnectionException $e) {
            Log::error('[MetaCloudApiWhatsAppGateway] Failed to download media binary', [
                'error' => $e->getMessage(),
            ]);

            return null;
        }

        if ($binaryResponse->failed()) {
            Log::error('[MetaCloudApiWhatsAppGateway] Media binary download failed', [
                'status' => $binaryResponse->status(),
            ]);

            return null;
        }

        $bytes = $binaryResponse->body();

        return [
            'bytes' => $bytes,
            'mime_type' => $mimeType,
            'file_size' => $parsedSize ?? strlen($bytes),
        ];
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function sendMessage(array $payload): ?string
    {
        $endpoint = $this->messagesEndpoint();
        $token = (string) config('whatsapp.access_token', '');

        if ($endpoint === null || $token === '') {
            Log::error('[MetaCloudApiWhatsAppGateway] Missing phone_number_id or access_token');

            return null;
        }

        try {
            $response = Http::withToken($token)
                ->acceptJson()
                ->timeout((int) config('whatsapp.timeout', 15))
                ->post($endpoint, $payload);
        } catch (ConnectionException $e) {
            Log::error('[MetaCloudApiWhatsAppGateway] Graph API unreachable', [
                'type' => $payload['type'] ?? null,
                'error' => $e->getMessage(),
            ]);

            return null;
        }

        if ($response->failed()) {
            Log::error('[MetaCloudApiWhatsAppGateway] Graph API rejected message', [
                'status' => $response->status(),
                'type' => $payload['type'] ?? null,
                'error_code' => $response->json('error.code'),
            ]);

            return null;
        }

        $wamid = $response->json('messages.0.id');

        return is_string($wamid) && $wamid !== '' ? $wamid : null;
    }

    private function messagesEndpoint(): ?string
    {
        $phoneId = (string) config('whatsapp.phone_number_id', '');
        if ($phoneId === '') {
            return null;
        }

        $baseUrl = rtrim((string) config('whatsapp.graph_url', 'https://graph.facebook.com'), '/');
        $version = trim((string) config('whatsapp.graph_version', 'v25.0'), '/');

        return "{$baseUrl}/{$version}/{$phoneId}/messages";
    }
}

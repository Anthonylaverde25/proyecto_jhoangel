<?php

declare(strict_types=1);

namespace App\Application\UseCases\WhatsApp;

use App\Core\Interfaces\IWhatsAppChannelRuntime;
use App\Core\Interfaces\IWhatsAppConversationRepository;
use App\Core\Interfaces\IWhatsAppGateway;
use App\Core\ValueObjects\InboundWhatsAppMessage;
use DateTimeImmutable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Validates the sender, records inbound messages idempotently (`wamid`) and queues the turn
 * (plan v2, Part 02 §1 & Part 03 §2).
 */
final class IngestWhatsAppWebhookUseCase
{
    private const UNAUTHORIZED_NOTICE = 'Este número no está habilitado.';
    private const UNCONFIGURED_NOTICE = 'El canal no está configurado.';
    private const UNAUTHORIZED_TTL_HOURS = 24;

    public function __construct(
        private readonly IWhatsAppChannelRuntime $runtime,
        private readonly IWhatsAppConversationRepository $conversations,
        private readonly IWhatsAppGateway $whatsapp,
    ) {
    }

    /**
     * @param array<string, mixed> $payload Raw JSON payload sent by Meta
     */
    public function __invoke(array $payload): void
    {
        if (!config('whatsapp.enabled', false)) {
            return;
        }

        $entries = is_array($payload['entry'] ?? null) ? $payload['entry'] : [];

        foreach ($entries as $entry) {
            $changes = is_array($entry['changes'] ?? null) ? $entry['changes'] : [];

            foreach ($changes as $change) {
                $value = is_array($change['value'] ?? null) ? $change['value'] : [];
                $this->processChangeValue($value);
            }
        }
    }

    /**
     * @param array<string, mixed> $value
     */
    private function processChangeValue(array $value): void
    {
        $statuses = is_array($value['statuses'] ?? null) ? $value['statuses'] : [];
        foreach ($statuses as $statusItem) {
            if (is_array($statusItem)) {
                $this->handleStatusUpdate($statusItem);
            }
        }

        $messages = is_array($value['messages'] ?? null) ? $value['messages'] : [];
        if ($messages === []) {
            return;
        }

        $profileNames = $this->extractProfileNames($value);

        foreach ($messages as $rawMessage) {
            if (!is_array($rawMessage)) {
                continue;
            }

            try {
                $this->handleInboundMessage($rawMessage, $profileNames);
            } catch (Throwable $e) {
                Log::error('[WhatsApp] Failed to ingest inbound message', [
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }

    /**
     * @param array<string, mixed> $statusItem
     */
    private function handleStatusUpdate(array $statusItem): void
    {
        $wamid = (string) ($statusItem['id'] ?? '');
        $status = (string) ($statusItem['status'] ?? '');

        if ($wamid === '' || $status === '') {
            return;
        }

        if ($status === 'failed') {
            $errors = is_array($statusItem['errors'] ?? null) ? $statusItem['errors'] : [];
            $firstError = is_array($errors[0] ?? null) ? $errors[0] : [];
            Log::warning('[WhatsApp] Outbound message delivery failed', [
                'wamid' => $wamid,
                'code' => $firstError['code'] ?? null,
                'title' => $firstError['title'] ?? null,
            ]);
        }

        $tenantId = (string) config('whatsapp.admin.tenant', '');
        if ($tenantId === '') {
            return;
        }

        $this->runtime->inTenant($tenantId, function () use ($wamid, $status): void {
            $this->conversations->updateOutboundStatus($wamid, $status);
        });
    }

    /**
     * @param array<string, mixed> $rawMessage
     * @param array<string, string> $profileNames wa_id => name
     */
    private function handleInboundMessage(array $rawMessage, array $profileNames): void
    {
        $from = (string) ($rawMessage['from'] ?? '');
        $wamid = (string) ($rawMessage['id'] ?? '');

        if ($from === '' || $wamid === '') {
            return;
        }

        $adminWaId = (string) config('whatsapp.admin.wa_id', '');

        if ($adminWaId === '' || $from !== $adminWaId) {
            if ($this->runtime->firstTimeWithin("whatsapp:unauthorized:{$from}", self::UNAUTHORIZED_TTL_HOURS)) {
                $this->whatsapp->sendText($from, self::UNAUTHORIZED_NOTICE);
            }

            return;
        }

        $tenantId = (string) config('whatsapp.admin.tenant', '');
        $adminEmail = (string) config('whatsapp.admin.user_email', '');
        $replyTo = (string) (config('whatsapp.admin.send_to') ?: $from);

        if ($tenantId === '' || $adminEmail === '') {
            Log::error('[WhatsApp] Missing WHATSAPP_ADMIN_TENANT or WHATSAPP_ADMIN_USER_EMAIL configuration');
            $this->whatsapp->sendText($replyTo, self::UNCONFIGURED_NOTICE);

            return;
        }

        $inbound = $this->parseInboundMessage($rawMessage, $from, $wamid, $profileNames[$from] ?? null);

        $queued = $this->runtime->inTenant($tenantId, function () use ($inbound, $adminEmail): ?array {
            $userId = $this->runtime->findUserIdByEmail($adminEmail);
            if ($userId === null) {
                return ['error' => 'user_not_found'];
            }

            $conversation = $this->conversations->findOrCreate(
                $inbound->waId,
                $userId,
                $inbound->profileName
            );

            $messageId = $this->conversations->recordInbound($conversation->getId(), $inbound);
            if ($messageId === null) {
                return ['duplicate' => true];
            }

            $this->conversations->touchInbound($conversation->getId(), new DateTimeImmutable());

            return [
                'conversation_id' => $conversation->getId(),
                'message_id' => $messageId,
            ];
        });

        if ($queued === null || isset($queued['error'])) {
            Log::error('[WhatsApp] Administrator tenant or user not found', [
                'tenant' => $tenantId,
            ]);
            $this->whatsapp->sendText($replyTo, self::UNCONFIGURED_NOTICE);

            return;
        }

        if (!empty($queued['duplicate'])) {
            return;
        }

        $this->runtime->inTenant($tenantId, function () use ($queued): void {
            $this->runtime->enqueueTurn((int) $queued['conversation_id'], (int) $queued['message_id']);
        });
    }

    /**
     * @param array<string, mixed> $raw
     */
    private function parseInboundMessage(
        array $raw,
        string $from,
        string $wamid,
        ?string $profileName
    ): InboundWhatsAppMessage {
        $type = (string) ($raw['type'] ?? '');
        $sentAt = isset($raw['timestamp']) && is_numeric($raw['timestamp'])
            ? (int) $raw['timestamp']
            : null;

        if ($type === 'text') {
            $body = isset($raw['text']['body']) ? (string) $raw['text']['body'] : '';

            return new InboundWhatsAppMessage(
                waId: $from,
                wamid: $wamid,
                kind: InboundWhatsAppMessage::KIND_TEXT,
                body: $body,
                profileName: $profileName,
                sentAt: $sentAt,
            );
        }

        if ($type === 'audio') {
            $mediaId = isset($raw['audio']['id']) ? trim((string) $raw['audio']['id']) : '';

            return new InboundWhatsAppMessage(
                waId: $from,
                wamid: $wamid,
                kind: InboundWhatsAppMessage::KIND_AUDIO,
                body: $mediaId !== '' ? "media:{$mediaId}" : null,
                profileName: $profileName,
                sentAt: $sentAt,
            );
        }

        if ($type === 'image') {
            // Body: "media:{id}", plus the caption on the next line when the photo carries one.
            $mediaId = isset($raw['image']['id']) ? trim((string) $raw['image']['id']) : '';
            $caption = isset($raw['image']['caption']) ? trim((string) $raw['image']['caption']) : '';
            $body = $mediaId !== '' ? "media:{$mediaId}" . ($caption !== '' ? "\n{$caption}" : '') : null;

            return new InboundWhatsAppMessage(
                waId: $from,
                wamid: $wamid,
                kind: InboundWhatsAppMessage::KIND_IMAGE,
                body: $body,
                profileName: $profileName,
                sentAt: $sentAt,
            );
        }

        // A quick reply of a message template (e.g. the service location reminder): its payload is the id.
        if ($type === 'button' && is_array($raw['button'] ?? null)) {
            return new InboundWhatsAppMessage(
                waId: $from,
                wamid: $wamid,
                kind: InboundWhatsAppMessage::KIND_BUTTON,
                body: isset($raw['button']['text']) ? (string) $raw['button']['text'] : null,
                choiceId: isset($raw['button']['payload']) ? (string) $raw['button']['payload'] : null,
                profileName: $profileName,
                sentAt: $sentAt,
            );
        }

        if ($type === 'interactive' && is_array($raw['interactive'] ?? null)) {
            $interactive = $raw['interactive'];
            $subType = (string) ($interactive['type'] ?? '');

            if ($subType === 'button_reply' && is_array($interactive['button_reply'] ?? null)) {
                $reply = $interactive['button_reply'];

                return new InboundWhatsAppMessage(
                    waId: $from,
                    wamid: $wamid,
                    kind: InboundWhatsAppMessage::KIND_BUTTON,
                    body: isset($reply['title']) ? (string) $reply['title'] : null,
                    choiceId: isset($reply['id']) ? (string) $reply['id'] : null,
                    profileName: $profileName,
                    sentAt: $sentAt,
                );
            }

            if ($subType === 'list_reply' && is_array($interactive['list_reply'] ?? null)) {
                $reply = $interactive['list_reply'];

                return new InboundWhatsAppMessage(
                    waId: $from,
                    wamid: $wamid,
                    kind: InboundWhatsAppMessage::KIND_LIST,
                    body: isset($reply['title']) ? (string) $reply['title'] : null,
                    choiceId: isset($reply['id']) ? (string) $reply['id'] : null,
                    profileName: $profileName,
                    sentAt: $sentAt,
                );
            }
        }

        return new InboundWhatsAppMessage(
            waId: $from,
            wamid: $wamid,
            kind: InboundWhatsAppMessage::KIND_UNSUPPORTED,
            body: null,
            profileName: $profileName,
            sentAt: $sentAt,
        );
    }

    /**
     * @param array<string, mixed> $value
     * @return array<string, string>
     */
    private function extractProfileNames(array $value): array
    {
        $contacts = is_array($value['contacts'] ?? null) ? $value['contacts'] : [];
        $names = [];

        foreach ($contacts as $contact) {
            if (!is_array($contact)) {
                continue;
            }
            $waId = (string) ($contact['wa_id'] ?? '');
            $name = isset($contact['profile']['name']) ? trim((string) $contact['profile']['name']) : '';
            if ($waId !== '' && $name !== '') {
                $names[$waId] = $name;
            }
        }

        return $names;
    }
}

<?php

declare(strict_types=1);

namespace App\Core\Interfaces;

/**
 * Outbound side of the WhatsApp Cloud API. Every send returns Meta's message id (wamid), or null
 * when Meta refused it; failures are logged by the implementation without the message body.
 */
interface IWhatsAppGateway
{
    public function sendText(string $to, string $body): ?string;

    /**
     * Interactive reply buttons (at most 3, titles up to 20 characters).
     *
     * @param array<string, string> $buttons id => title
     */
    public function sendButtons(string $to, string $body, array $buttons): ?string;

    /**
     * Interactive list (at most 10 rows, titles up to 24 characters).
     *
     * @param array<string, string> $rows id => title
     */
    public function sendList(string $to, string $body, string $buttonLabel, array $rows): ?string;

    /** Marks an inbound message as read and shows "typing…" while the reply is prepared. Best effort. */
    public function markReadAndTyping(string $wamid): void;

    /**
     * Fetches the temporary download URL for a media ID and downloads its bytes in memory.
     *
     * @return array{bytes: string, mime_type: string, file_size: ?int}|null
     */
    public function downloadMedia(string $mediaId): ?array;
}

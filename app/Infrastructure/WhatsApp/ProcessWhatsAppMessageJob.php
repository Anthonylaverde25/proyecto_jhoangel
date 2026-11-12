<?php

declare(strict_types=1);

namespace App\Infrastructure\WhatsApp;

use App\Application\UseCases\WhatsApp\ProcessWhatsAppMessageUseCase;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Throwable;

/**
 * Sequential queue job for a WhatsApp turn (plan v2, Part 03 §3).
 *
 * Runs on the `whatsapp` queue, without overlapping turns of the same conversation,
 * with 3 attempts (10, 30 and 60 s backoff) and a 150 s timeout.
 */
final class ProcessWhatsAppMessageJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 3;

    public int $timeout = 150;

    public function __construct(
        public readonly int $conversationId,
        public readonly int $messageId,
    ) {
        $this->onQueue('whatsapp');
    }

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [10, 30, 60];
    }

    /**
     * @return list<object>
     */
    public function middleware(): array
    {
        return [
            (new WithoutOverlapping("whatsapp-conversation-{$this->conversationId}"))
                ->releaseAfter(30)
                ->expireAfter(180),
        ];
    }

    public function handle(ProcessWhatsAppMessageUseCase $useCase): void
    {
        ($useCase)($this->messageId);
    }

    public function failed(Throwable $e): void
    {
        app(ProcessWhatsAppMessageUseCase::class)->failTurn($this->messageId, $e->getMessage());
    }
}

<?php

declare(strict_types=1);

namespace App\Core\Interfaces;

/**
 * Framework services the WhatsApp channel needs and the domain must not know: entering the
 * administrator's tenant from the central webhook, the tenant host ai-agent must call, queueing a
 * turn and remembering a once-a-day notice.
 */
interface IWhatsAppChannelRuntime
{
    /**
     * Runs `$callback` inside the tenant, or returns null when the tenant does not exist.
     *
     * @template T
     * @param callable(): T $callback
     * @return T|null
     */
    public function inTenant(string $tenantId, callable $callback): mixed;

    /** Main domain of the current tenant, as ai-agent must send it in the Host header. */
    public function currentTenantHost(): string;

    /** @return int|null id of the user with that email in the current tenant */
    public function findUserIdByEmail(string $email): ?int;

    /** Queues the turn of one inbound message; turns of the same conversation never overlap. */
    public function enqueueTurn(int $conversationId, int $messageId): void;

    /** True the first time a key is seen within `$hours`; false while it is remembered. */
    public function firstTimeWithin(string $key, int $hours): bool;
}

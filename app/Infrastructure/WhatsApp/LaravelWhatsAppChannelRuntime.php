<?php

declare(strict_types=1);

namespace App\Infrastructure\WhatsApp;

use App\Core\Interfaces\IWhatsAppChannelRuntime;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\Cache;

final class LaravelWhatsAppChannelRuntime implements IWhatsAppChannelRuntime
{
    public function inTenant(string $tenantId, callable $callback): mixed
    {
        if ($tenantId === '') {
            return null;
        }

        if (tenancy()->initialized && (string) tenant()?->getTenantKey() === $tenantId) {
            return $callback();
        }

        $tenant = Tenant::query()->find($tenantId);
        if ($tenant === null) {
            return null;
        }

        return $tenant->run(static fn () => $callback());
    }

    public function currentTenantHost(): string
    {
        if (tenancy()->initialized && tenant() !== null) {
            $domain = tenant()->domains()->value('domain');
            if (is_string($domain) && $domain !== '') {
                return $domain;
            }
        }

        $host = parse_url((string) config('app.url', 'http://localhost'), PHP_URL_HOST);

        return is_string($host) && $host !== '' ? $host : 'localhost';
    }

    public function findUserIdByEmail(string $email): ?int
    {
        if ($email === '') {
            return null;
        }

        $id = User::query()->where('email', $email)->value('id');

        return $id !== null ? (int) $id : null;
    }

    public function enqueueTurn(int $conversationId, int $messageId): void
    {
        ProcessWhatsAppMessageJob::dispatch($conversationId, $messageId);
    }

    public function firstTimeWithin(string $key, int $hours): bool
    {
        return Cache::add($key, true, now()->addHours($hours));
    }
}

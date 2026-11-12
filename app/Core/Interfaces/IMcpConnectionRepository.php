<?php

declare(strict_types=1);

namespace App\Core\Interfaces;

use App\Core\Entities\McpConnectionEntity;
use DateTimeImmutable;

interface IMcpConnectionRepository
{
    /** @return list<McpConnectionEntity> newest first, revoked and expired included; WhatsApp ones left out */
    public function findAllForOwner(int $userId, int $companyId): array;

    public function findForOwner(int $connectionId, int $userId, int $companyId): ?McpConnectionEntity;

    public function findById(int $connectionId): ?McpConnectionEntity;

    /** The live connection behind a Sanctum token, with user and company names loaded. */
    public function findActiveByAccessTokenId(int $personalAccessTokenId): ?McpConnectionEntity;

    public function findActiveByRefreshTokenHash(string $refreshTokenHash): ?McpConnectionEntity;

    /** @return list<McpConnectionEntity> live OAuth connections of this user and company for one client */
    public function findActiveOAuthForClient(int $userId, int $companyId, int $oauthClientId): array;

    public function countActiveManualForOwner(int $userId, int $companyId): int;

    public function save(McpConnectionEntity $connection, ?string $refreshTokenHash = null): McpConnectionEntity;

    /**
     * Points the connection to a new access token and refresh token (OAuth rotation), only if
     * the refresh token is still the expected one; false when a concurrent refresh won.
     */
    public function rotateCredentials(
        int $connectionId,
        string $expectedRefreshTokenHash,
        int $personalAccessTokenId,
        string $refreshTokenHash
    ): bool;

    /**
     * Points the connection to another access token (or none) and renews its validity. Not the
     * OAuth rotation: there is no refresh token to check. Used by the WhatsApp channel per turn.
     *
     * @return int|null the token it pointed to before, for the caller to revoke
     */
    public function swapAccessToken(int $connectionId, ?int $personalAccessTokenId, DateTimeImmutable $expiresAt): ?int;

    public function markRevoked(int $connectionId, ?int $revokedByUserId): void;
}

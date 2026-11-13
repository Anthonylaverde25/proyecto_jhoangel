<?php

declare(strict_types=1);

namespace App\Core\Interfaces;

use App\Core\Entities\UserInvitationEntity;

interface IUserInvitationRepository
{
    public function save(UserInvitationEntity $invitation, string $tokenHash, ?int $invitedByUserId): UserInvitationEntity;

    /** Resolved by hash: the plaintext never reaches the store. */
    public function findByPlainToken(string $plainToken): ?UserInvitationEntity;

    public function markAccepted(int $invitationId, int $userId): void;

    /** A professional has at most one live invitation; issuing a new one supersedes it. */
    public function revokePending(int $veterinarianId, int $companyId): void;

    /** @return list<UserInvitationEntity> member invitations not accepted and still in force */
    public function pendingMembers(int $companyId): array;

    /** An address has at most one live member invitation per company; a new one supersedes it. */
    public function revokePendingMember(string $email, int $companyId): void;

    /** Expires one pending member invitation; false when there is none with that id. */
    public function revokeMember(int $invitationId, int $companyId): bool;
}

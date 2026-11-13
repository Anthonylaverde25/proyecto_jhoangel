<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Core\Entities\UserInvitationEntity;
use App\Core\Enums\SystemRole;
use App\Infrastructure\Access\RoleIds;
use Illuminate\Support\Facades\DB;
use App\Core\Interfaces\IUserInvitationRepository;
use App\Models\UserInvitation;
use DateTimeImmutable;
use Illuminate\Support\Carbon;

class EloquentUserInvitationRepository implements IUserInvitationRepository
{
    public function save(UserInvitationEntity $invitation, string $tokenHash, ?int $invitedByUserId): UserInvitationEntity
    {
        $model = UserInvitation::create([
            'company_id' => $invitation->getCompanyId(),
            'veterinarian_id' => $invitation->getVeterinarianId(),
            'role_id' => $invitation->getRole() ? RoleIds::of($invitation->getRole()) : null,
            'email' => $invitation->getEmail(),
            'token_hash' => $tokenHash,
            'expires_at' => $invitation->getExpiresAt()->format('Y-m-d H:i:s'),
            'invited_by_user_id' => $invitedByUserId,
        ]);

        return $this->toDomain($model->fresh(['veterinarian', 'company']), $invitation->getPlainToken());
    }

    public function findByPlainToken(string $plainToken): ?UserInvitationEntity
    {
        $model = UserInvitation::withoutGlobalScopes()
            ->with(['veterinarian', 'company'])
            ->where('token_hash', hash('sha256', $plainToken))
            ->first();

        return $model ? $this->toDomain($model) : null;
    }

    public function markAccepted(int $invitationId, int $userId): void
    {
        UserInvitation::withoutGlobalScopes()
            ->where('id', $invitationId)
            ->update(['accepted_at' => Carbon::now(), 'accepted_user_id' => $userId]);
    }

    public function revokePending(int $veterinarianId, int $companyId): void
    {
        // Expiring rather than deleting: an invitation that was sent is a fact, and the reason a
        // link stopped working is worth being able to answer.
        UserInvitation::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('veterinarian_id', $veterinarianId)
            ->whereNull('accepted_at')
            ->update(['expires_at' => Carbon::now()->subSecond()]);
    }

    public function pendingMembers(int $companyId): array
    {
        return UserInvitation::withoutGlobalScopes()
            ->with('company')
            ->where('company_id', $companyId)
            ->whereNotNull('role_id')
            ->whereNull('accepted_at')
            ->where('expires_at', '>', Carbon::now())
            ->orderBy('email')
            ->get()
            ->map(fn (UserInvitation $model) => $this->toDomain($model))
            ->values()
            ->all();
    }

    public function revokePendingMember(string $email, int $companyId): void
    {
        UserInvitation::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->whereNotNull('role_id')
            ->where('email', $email)
            ->whereNull('accepted_at')
            ->update(['expires_at' => Carbon::now()->subSecond()]);
    }

    public function revokeMember(int $invitationId, int $companyId): bool
    {
        return UserInvitation::withoutGlobalScopes()
            ->where('id', $invitationId)
            ->where('company_id', $companyId)
            ->whereNotNull('role_id')
            ->whereNull('accepted_at')
            ->where('expires_at', '>', Carbon::now())
            ->update(['expires_at' => Carbon::now()->subSecond()]) > 0;
    }

    private function toDomain(UserInvitation $model, ?string $plainToken = null): UserInvitationEntity
    {
        $roleCode = $model->role_id ? DB::table('roles')->where('id', $model->role_id)->value('code') : null;

        return new UserInvitationEntity(
            id: (int) $model->id,
            companyId: (int) $model->company_id,
            veterinarianId: $model->veterinarian_id !== null ? (int) $model->veterinarian_id : null,
            email: (string) $model->email,
            expiresAt: new DateTimeImmutable((string) $model->expires_at),
            acceptedAt: $model->accepted_at ? new DateTimeImmutable((string) $model->accepted_at) : null,
            veterinarianName: $model->relationLoaded('veterinarian') ? $model->veterinarian?->name : null,
            licenseNumber: $model->relationLoaded('veterinarian') ? $model->veterinarian?->license_number : null,
            plainToken: $plainToken,
            role: $roleCode !== null ? SystemRole::tryFrom((string) $roleCode) : null,
            companyName: $model->relationLoaded('company') ? $model->company?->name : null,
        );
    }
}

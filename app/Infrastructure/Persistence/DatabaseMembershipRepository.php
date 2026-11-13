<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Core\Entities\MembershipEntity;
use App\Core\Entities\PermissionGrantEntity;
use App\Core\Enums\SystemRole;
use App\Core\Interfaces\IMembershipRepository;
use App\Infrastructure\Access\RoleIds;
use DateTimeImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class DatabaseMembershipRepository implements IMembershipRepository
{
    public function listForCompany(int $companyId): array
    {
        return $this->hydrate($this->baseQuery()->where('company_user.company_id', $companyId)->get());
    }

    public function find(int $membershipId, int $companyId): ?MembershipEntity
    {
        return $this->hydrate(
            $this->baseQuery()->where('company_user.id', $membershipId)->where('company_user.company_id', $companyId)->get()
        )[0] ?? null;
    }

    public function findByUser(int $userId, int $companyId): ?MembershipEntity
    {
        return $this->hydrate(
            $this->baseQuery()->where('company_user.user_id', $userId)->where('company_user.company_id', $companyId)->get()
        )[0] ?? null;
    }

    public function add(int $companyId, int $userId, SystemRole $role, ?int $employeeId = null): int
    {
        $now = now();

        return (int) DB::table('company_user')->insertGetId([
            'company_id' => $companyId,
            'user_id' => $userId,
            'employee_id' => $employeeId,
            'role_id' => RoleIds::of($role),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    public function changeRole(int $membershipId, SystemRole $role): void
    {
        DB::table('company_user')->where('id', $membershipId)->update([
            'role_id' => RoleIds::of($role),
            'updated_at' => now(),
        ]);
    }

    public function remove(int $membershipId): void
    {
        // Its single grants go with it (cascade): they belonged to that access, not to the person.
        DB::table('company_user')->where('id', $membershipId)->delete();
    }

    public function grant(
        int $membershipId,
        string $permissionCode,
        ?string $reason,
        ?DateTimeImmutable $expiresAt,
        int $grantedByUserId,
    ): int {
        $now = now();

        return (int) DB::table('company_user_permissions')->insertGetId([
            'company_user_id' => $membershipId,
            'permission_id' => DB::table('permissions')->where('code', $permissionCode)->value('id'),
            'granted_by_user_id' => $grantedByUserId,
            'reason' => $reason,
            'starts_at' => $now,
            'expires_at' => $expiresAt?->format('Y-m-d H:i:s'),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    public function revokeGrant(int $membershipId, int $grantId, int $revokedByUserId): bool
    {
        return DB::table('company_user_permissions')
            ->where('id', $grantId)
            ->where('company_user_id', $membershipId)
            ->whereNull('revoked_at')
            ->update(['revoked_at' => now(), 'revoked_by_user_id' => $revokedByUserId, 'updated_at' => now()]) > 0;
    }

    private function baseQuery(): \Illuminate\Database\Query\Builder
    {
        return DB::table('company_user')
            ->join('users', 'users.id', '=', 'company_user.user_id')
            ->join('roles', 'roles.id', '=', 'company_user.role_id')
            ->orderByDesc('roles.rank')
            ->orderBy('users.name')
            ->select([
                'company_user.id',
                'company_user.company_id',
                'company_user.user_id',
                'users.name as user_name',
                'users.email as user_email',
                'users.must_change_password',
                'roles.code as role_code',
            ]);
    }

    /**
     * @param Collection<int, object> $rows
     * @return list<MembershipEntity>
     */
    private function hydrate(Collection $rows): array
    {
        if ($rows->isEmpty()) {
            return [];
        }

        $now = now();
        $grants = DB::table('company_user_permissions')
            ->join('permissions', 'permissions.id', '=', 'company_user_permissions.permission_id')
            ->leftJoin('users as granters', 'granters.id', '=', 'company_user_permissions.granted_by_user_id')
            ->whereIn('company_user_permissions.company_user_id', $rows->pluck('id'))
            ->whereNull('company_user_permissions.revoked_at')
            ->where(fn ($query) => $query
                ->whereNull('company_user_permissions.expires_at')
                ->orWhere('company_user_permissions.expires_at', '>', $now))
            ->orderBy('permissions.code')
            ->get([
                'company_user_permissions.id',
                'company_user_permissions.company_user_id',
                'company_user_permissions.reason',
                'company_user_permissions.starts_at',
                'company_user_permissions.expires_at',
                'permissions.code',
                'permissions.name',
                'granters.name as granted_by_name',
            ])
            ->groupBy('company_user_id');

        return $rows->map(fn (object $row) => new MembershipEntity(
            id: (int) $row->id,
            companyId: (int) $row->company_id,
            userId: (int) $row->user_id,
            userName: (string) $row->user_name,
            userEmail: (string) $row->user_email,
            role: SystemRole::from((string) $row->role_code),
            mustChangePassword: (bool) $row->must_change_password,
            grants: collect($grants->get($row->id, []))->map(fn (object $grant) => new PermissionGrantEntity(
                id: (int) $grant->id,
                code: (string) $grant->code,
                name: (string) $grant->name,
                reason: $grant->reason,
                startsAt: new DateTimeImmutable((string) $grant->starts_at),
                expiresAt: $grant->expires_at ? new DateTimeImmutable((string) $grant->expires_at) : null,
                grantedByName: $grant->granted_by_name,
            ))->values()->all(),
        ))->values()->all();
    }
}

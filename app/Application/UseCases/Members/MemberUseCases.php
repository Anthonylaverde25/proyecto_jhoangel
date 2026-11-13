<?php

declare(strict_types=1);

namespace App\Application\UseCases\Members;

/** Aggregator of "Usuarios y permisos", so the controller takes one dependency. */
final class MemberUseCases
{
    public function __construct(
        public readonly ListMembersUseCase $list,
        public readonly GetAccessCatalogUseCase $catalog,
        public readonly CreateMemberUseCase $create,
        public readonly InviteMemberUseCase $invite,
        public readonly RevokeMemberInvitationUseCase $revokeInvitation,
        public readonly ChangeMemberRoleUseCase $changeRole,
        public readonly RemoveMemberUseCase $remove,
        public readonly GrantMemberPermissionUseCase $grant,
        public readonly RevokeMemberPermissionUseCase $revokeGrant,
    ) {
    }
}

<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Core\Access\MembershipRules;
use App\Core\Entities\MembershipEntity;
use App\Core\Entities\PermissionGrantEntity;
use App\Core\Exceptions\MembershipDomainException;
use App\Core\Enums\SystemRole;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One member as "Usuarios y permisos" shows them. `can_manage` and `blocked_reason` come from the
 * same rules the API enforces, so the screen hides what the server would reject.
 *
 * @property-read MembershipEntity $resource
 */
class MembershipResource extends JsonResource
{
    public function __construct(MembershipEntity $resource, private readonly ?SystemRole $actorRole = null, private readonly ?int $actorUserId = null)
    {
        parent::__construct($resource);
    }

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $member = $this->resource;
        $blocked = null;

        if ($this->actorRole !== null) {
            try {
                MembershipRules::assertCanManage($this->actorRole, $member->getRole(), $member->getUserId() === $this->actorUserId);
            } catch (MembershipDomainException $e) {
                $blocked = $e->getMessage();
            }
        }

        return [
            'id' => $member->getId(),
            'user' => [
                'id' => $member->getUserId(),
                'name' => $member->getUserName(),
                'email' => $member->getUserEmail(),
            ],
            'role' => [
                'code' => $member->getRole()->value,
                'name' => $member->getRole()->label(),
                'rank' => $member->getRole()->rank(),
            ],
            'is_self' => $member->getUserId() === $this->actorUserId,
            'must_change_password' => $member->mustChangePassword(),
            'can_manage' => $this->actorRole !== null && $blocked === null,
            'blocked_reason' => $blocked,
            'grants' => array_map(fn (PermissionGrantEntity $grant) => [
                'id' => $grant->getId(),
                'code' => $grant->getCode(),
                'name' => $grant->getName(),
                'reason' => $grant->getReason(),
                'starts_at' => $grant->getStartsAt()->format('Y-m-d H:i:s'),
                'expires_at' => $grant->getExpiresAt()?->format('Y-m-d H:i:s'),
                'granted_by' => $grant->getGrantedByName(),
            ], $member->getGrants()),
        ];
    }
}

<?php

declare(strict_types=1);

namespace App\Application\UseCases\Members;

use App\Application\Services\Members\MemberGuard;
use App\Core\Interfaces\IMembershipRepository;

/** Takes a member out of the company. The account stays, with its other companies. */
final class RemoveMemberUseCase
{
    public function __construct(
        private readonly MemberGuard $guard,
        private readonly IMembershipRepository $memberships,
    ) {
    }

    public function __invoke(int $membershipId): void
    {
        $actor = $this->guard->actor();
        $this->guard->target($membershipId, $actor);

        $this->memberships->remove($membershipId);
    }
}

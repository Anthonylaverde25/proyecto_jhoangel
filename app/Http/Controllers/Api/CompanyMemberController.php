<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Application\Services\Members\MemberGuard;
use App\Application\UseCases\Members\MemberActor;
use App\Application\UseCases\Members\MemberUseCases;
use App\Core\Entities\MembershipEntity;
use App\Core\Entities\UserInvitationEntity;
use App\Core\Enums\SystemRole;
use App\Core\ValueObjects\NewEmployeeData;
use App\Http\Controllers\Controller;
use App\Http\Resources\MembershipResource;
use DateTimeImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

/**
 * "Usuarios y permisos" of the active company (settings.users.manage, on the route). Thin: the
 * rank rules live in MembershipRules, applied by the use cases.
 */
class CompanyMemberController extends Controller
{
    public function __construct(
        private readonly MemberUseCases $members,
        private readonly MemberGuard $guard,
    ) {
    }

    public function index(): JsonResponse
    {
        $result = ($this->members->list)();
        $actor = $result['actor'];

        return response()->json([
            'members' => array_map(fn (MembershipEntity $m) => $this->member($m, $actor), $result['members']),
            'invitations' => array_map(fn (UserInvitationEntity $i) => $this->invitation($i), $result['invitations']),
        ]);
    }

    public function catalog(): JsonResponse
    {
        return response()->json(($this->members->catalog)());
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'first_name' => ['required', 'string', 'max:100'],
            'last_name' => ['required', 'string', 'max:100'],
            'phone' => ['required', 'string', 'max:50'],
            'email' => ['required', 'email', 'max:150'],
            'password' => ['required', 'string', 'min:8'],
            'role' => ['required', Rule::enum(SystemRole::class)],
        ], [
            'first_name.required' => 'Falta el nombre.',
            'last_name.required' => 'Falta el apellido.',
            'phone.required' => 'Falta el teléfono.',
            'password.min' => 'La clave inicial tiene que tener al menos 8 caracteres.',
            'email.email' => 'Ese correo no es válido.',
        ]);

        $member = ($this->members->create)(
            new NewEmployeeData($data['first_name'], $data['last_name'], $data['phone']),
            $data['email'], $data['password'],
            SystemRole::from($data['role'])
        );

        return response()->json($this->member($member, $this->guard->actor()), 201);
    }

    public function invite(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email', 'max:150'],
            'role' => ['required', Rule::enum(SystemRole::class)],
        ], ['email.email' => 'Ese correo no es válido.']);

        $result = ($this->members->invite)($data['email'], SystemRole::from($data['role']));

        return response()->json([
            'invitation' => $this->invitation($result['invitation']),
            // The one moment this link is visible: only its hash is stored.
            'accept_url' => $result['accept_url'],
            'mail_sent' => $result['mail']['sent'],
            'mail_error' => $result['mail']['error'],
        ], 201);
    }

    public function revokeInvitation(int $id): Response
    {
        ($this->members->revokeInvitation)($id);

        return response()->noContent();
    }

    public function changeRole(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['role' => ['required', Rule::enum(SystemRole::class)]]);
        $member = ($this->members->changeRole)($id, SystemRole::from($data['role']));

        return response()->json($this->member($member, $this->guard->actor()));
    }

    public function destroy(int $id): Response
    {
        ($this->members->remove)($id);

        return response()->noContent();
    }

    public function grant(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'permission' => ['required', 'string', 'max:120'],
            'reason' => ['nullable', 'string', 'max:255'],
            'expires_at' => ['nullable', 'date'],
        ]);

        $member = ($this->members->grant)(
            $id,
            $data['permission'],
            $data['reason'] ?? null,
            isset($data['expires_at']) ? new DateTimeImmutable((string) $data['expires_at']) : null,
        );

        return response()->json($this->member($member, $this->guard->actor()), 201);
    }

    public function revokeGrant(int $id, int $grantId): JsonResponse
    {
        $member = ($this->members->revokeGrant)($id, $grantId);

        return response()->json($this->member($member, $this->guard->actor()));
    }

    /** @return array<string, mixed> */
    private function member(MembershipEntity $member, MemberActor $actor): array
    {
        return (new MembershipResource($member, $actor->role, $actor->userId))->resolve();
    }

    /** @return array<string, mixed> */
    private function invitation(UserInvitationEntity $invitation): array
    {
        return [
            'id' => $invitation->getId(),
            'email' => $invitation->getEmail(),
            'role' => ['code' => $invitation->getRole()?->value, 'name' => $invitation->getRole()?->label()],
            'expires_at' => $invitation->getExpiresAt()->format('Y-m-d H:i:s'),
        ];
    }
}

<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Core\Access\Permission;
use App\Core\Entities\McpConnectionEntity;
use App\Core\Interfaces\IAccessControl;
use App\Core\Interfaces\IMcpConnectionRepository;
use App\Core\Interfaces\IMcpTokenGateway;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

/**
 * Narrows what a token minted for an AI client (MCP) can do, whatever route it reaches.
 *
 * Such a token belongs to a real user and, left alone, would read and write everything that
 * user can. Here it is pinned to reading (plus the few writes in ALLOWED_WRITES), to the company its connection was issued for, and kept
 * away from the routes that manage connections or grant new ones. Session tokens (`*`) pass
 * untouched. Registered globally on the `api` group, so it also covers routes that still lack
 * `auth:sanctum`.
 */
final class RestrictMcpTokenScope
{
    /** Request attribute holding the McpConnectionEntity behind an AI client token. */
    public const CONNECTION_ATTRIBUTE = 'mcp_connection';

    private const READ_METHODS = ['GET', 'HEAD'];

    /** @var array<string, list<string>> the only writes allowed to an MCP token, by method */
    private const ALLOWED_WRITES = [
        'POST' => [
            'api/tasks/ai',
            'api/caravans/*/ai-weighing',
            'api/caravans/*/ai-category-change',
            'api/caravans/*/ai-death',
            'api/item-documents/ai-consumptions',
            'api/service-orders/ai-diagnoses',
            'api/service-orders/ai-withdraw-bulls',
            'api/service-orders/*/ai-close',
            'api/entry-orders/*/ai-dtes',
            'api/entry-orders/*/ai-receive',
            'api/entry-orders/*/ai-identify',
            'api/birth-orders/ai-births',
            'api/caravans/ai-tag-calves',
            'api/caravans/ai-abortions',
            'api/weaning-orders/ai-register',
            'api/weaning-orders/ai-execute',
            'api/batches/*/ai-paddock-move',
            'api/paddocks/*/ai-rotate',
            'api/batches/*/ai-weighings',
            'api/batches/*/ai-breeding-step',
            'api/paddocks/*/ai-weighings',
            'api/service-incidents/*/ai-register-service',
        ],
        'PUT' => ['api/entry-orders/*/dtes/*/ai-document'],
        'PATCH' => ['api/tasks/*/ai', 'api/entry-orders/*/dtes/*/ai-head-count'],
    ];

    /**
     * Reads an AI client never gets: where the field is (paddock outlines) is sensitive and no tool
     * needs it (mapa de potreros, RNF5 / DI4).
     */
    private const DENIED_READS = ['api/paddocks/boundaries'];

    public function __construct(
        private readonly IMcpConnectionRepository $connections,
        private readonly IAccessControl $access,
    ) {
    }

    public function handle(Request $request, Closure $next): Response
    {
        // Runs before the route-level guard, as CompanyContextMiddleware does.
        $token = ($request->user() ?? auth('sanctum')->user())?->currentAccessToken();

        // A session token answers can('mcp:read') === true through '*': only an exact match is an MCP token.
        if (!$token instanceof PersonalAccessToken || $token->abilities !== [IMcpTokenGateway::ABILITY]) {
            return $next($request);
        }

        if (!in_array($request->method(), self::READ_METHODS, true) && !$this->isAllowedWrite($request)) {
            return $this->deny('Una conexión de IA sólo puede consultar y registrar lo permitido; esta acción se hace desde el sistema.');
        }

        if ($request->is(...self::DENIED_READS)) {
            return $this->deny('La ubicación del campo no se comparte con conexiones de IA.');
        }

        $isSessionRoute = $request->is('api/mcp/session');
        if (!$isSessionRoute && ($request->is('api/mcp/*') || $request->is('api/assistant/*'))) {
            return $this->deny('Una conexión de IA no puede usar esta sección.');
        }

        $connection = $this->connections->findActiveByAccessTokenId((int) $token->getKey());
        if ($connection === null) {
            return response()->json(['message' => 'La conexión de IA fue revocada o venció.'], Response::HTTP_UNAUTHORIZED);
        }

        // A connection the member made from Configuración → Conexiones de IA (manual token or OAuth)
        // works only while they may connect AI clients in that company: losing settings.ai.manage
        // cuts it at once. The WhatsApp channel is not such a connection: its turn token is minted
        // by the system for whoever writes, and it acts with that member's own permissions.
        if (
            $connection->getSource() !== McpConnectionEntity::SOURCE_WHATSAPP
            && !$this->access->permissionsFor($connection->getUserId(), $connection->getCompanyId())->has(Permission::SETTINGS_AI_MANAGE)
        ) {
            return $this->deny('El rol del usuario en esta empresa ya no permite conexiones de IA. Tiene que pedírselo al dueño o al administrador.');
        }

        // The session endpoint is how ai-agent learns the company, so it is the only route without the header.
        if (!$isSessionRoute && (int) $request->header('X-Company-ID', '0') !== $connection->getCompanyId()) {
            return $this->deny('Esta conexión de IA pertenece a otra empresa.');
        }

        // The connection already read here tells AiClientOriginResolver the channel of an AI write.
        $request->attributes->set(self::CONNECTION_ATTRIBUTE, $connection);

        return $next($request);
    }

    /** Writes are closed by default; each one an AI client may perform is listed by method and path. */
    private function isAllowedWrite(Request $request): bool
    {
        foreach (self::ALLOWED_WRITES[$request->method()] ?? [] as $path) {
            if ($request->is($path)) {
                return true;
            }
        }

        return false;
    }

    private function deny(string $message): JsonResponse
    {
        return response()->json(['message' => $message], Response::HTTP_FORBIDDEN);
    }
}

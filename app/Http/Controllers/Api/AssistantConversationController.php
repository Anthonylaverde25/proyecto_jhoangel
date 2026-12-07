<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Application\DTOs\Assistant\SendAssistantMessageDTO;
use App\Application\UseCases\Assistant\CreateAssistantConversationUseCase;
use App\Application\UseCases\Assistant\DeleteAssistantConversationUseCase;
use App\Application\UseCases\Assistant\GetAssistantConversationUseCase;
use App\Application\UseCases\Assistant\ListAssistantConversationsUseCase;
use App\Application\UseCases\Assistant\SendAssistantMessageUseCase;
use App\Application\UseCases\Assistant\UpdateAssistantConversationUseCase;
use App\Core\Interfaces\ICompanyContext;
use App\Http\Controllers\Controller;
use App\Http\Requests\Assistant\CreateAssistantConversationRequest;
use App\Http\Requests\Assistant\ListAssistantConversationsRequest;
use App\Http\Requests\Assistant\SendAssistantMessageRequest;
use App\Http\Requests\Assistant\UpdateAssistantConversationRequest;
use App\Http\Resources\AssistantConversationResource;
use App\Http\Resources\AssistantMessageResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Persisted web virtual assistant conversations. Every endpoint is strictly scoped to the active
 * company (ICompanyContext / X-Company-ID) and the authenticated Sanctum user.
 */
final class AssistantConversationController extends Controller
{
    private const NOT_FOUND_MESSAGE = 'La conversación no existe.';

    public function __construct(
        private readonly ListAssistantConversationsUseCase $listConversations,
        private readonly CreateAssistantConversationUseCase $createConversation,
        private readonly GetAssistantConversationUseCase $getConversation,
        private readonly UpdateAssistantConversationUseCase $updateConversation,
        private readonly DeleteAssistantConversationUseCase $deleteConversation,
        private readonly SendAssistantMessageUseCase $sendMessage,
        private readonly ICompanyContext $companyContext,
    ) {
    }

    public function index(ListAssistantConversationsRequest $request): JsonResponse
    {
        $conversations = ($this->listConversations)(
            companyId: $this->companyId($request),
            userId: $this->userId($request),
            archived: $request->archived(),
            limit: $request->limit(),
            search: $request->search(),
        );

        return response()->json([
            'data' => AssistantConversationResource::collection($conversations)->resolve($request),
        ]);
    }

    public function store(CreateAssistantConversationRequest $request): JsonResponse
    {
        $conversation = ($this->createConversation)(
            companyId: $this->companyId($request),
            userId: $this->userId($request),
            title: $request->validated('title'),
        );

        return (new AssistantConversationResource($conversation))
            ->response()
            ->setStatusCode(201);
    }

    public function show(Request $request, string $uuid): JsonResponse
    {
        $companyId = $this->companyId($request);
        if ($companyId <= 0) {
            return response()->json(['message' => self::NOT_FOUND_MESSAGE], 404);
        }

        $conversation = ($this->getConversation)($uuid, $companyId, $this->userId($request));

        if ($conversation === null) {
            return response()->json(['message' => self::NOT_FOUND_MESSAGE], 404);
        }

        return (new AssistantConversationResource($conversation))->response();
    }

    public function update(UpdateAssistantConversationRequest $request, string $uuid): JsonResponse
    {
        $validated = $request->validated();

        $conversation = ($this->updateConversation)(
            uuid: $uuid,
            companyId: $this->companyId($request),
            userId: $this->userId($request),
            title: array_key_exists('title', $validated) ? (string) $validated['title'] : null,
            archived: array_key_exists('archived', $validated) ? (bool) $validated['archived'] : null,
        );

        if ($conversation === null) {
            return response()->json(['message' => self::NOT_FOUND_MESSAGE], 404);
        }

        return (new AssistantConversationResource($conversation))->response();
    }

    public function destroy(Request $request, string $uuid): JsonResponse|Response
    {
        $companyId = $this->companyId($request);
        if ($companyId <= 0) {
            return response()->json(['message' => self::NOT_FOUND_MESSAGE], 404);
        }

        $deleted = ($this->deleteConversation)($uuid, $companyId, $this->userId($request));

        if (!$deleted) {
            return response()->json(['message' => self::NOT_FOUND_MESSAGE], 404);
        }

        return response()->noContent();
    }

    public function sendMessage(SendAssistantMessageRequest $request, string $uuid): JsonResponse
    {
        $result = ($this->sendMessage)(new SendAssistantMessageDTO(
            conversationUuid: $uuid,
            message: (string) $request->validated('message'),
            userToken: (string) $request->bearerToken(),
            tenantHost: $request->getHttpHost(),
            companyId: $this->companyId($request),
            userId: $this->userId($request),
        ));

        if ($result === null) {
            return response()->json(['message' => self::NOT_FOUND_MESSAGE], 404);
        }

        if ($result->errorMessage !== null) {
            return response()->json([
                'message' => $result->errorDetail,
                'data' => [
                    'conversation' => (new AssistantConversationResource($result->conversation))->resolve($request),
                    'user_message' => (new AssistantMessageResource($result->userMessage))->resolve($request),
                    'error_message' => (new AssistantMessageResource($result->errorMessage))->resolve($request),
                    'resolved_confirmation' => $result->resolvedConfirmation,
                ],
            ], 502);
        }

        return response()->json([
            'data' => [
                'conversation' => (new AssistantConversationResource($result->conversation))->resolve($request),
                'user_message' => (new AssistantMessageResource($result->userMessage))->resolve($request),
                'assistant_message' => (new AssistantMessageResource($result->assistantMessage))->resolve($request),
                'resolved_confirmation' => $result->resolvedConfirmation,
            ],
        ]);
    }

    private function companyId(Request $request): int
    {
        return (int) ($this->companyContext->getCompanyId() ?? $request->header('X-Company-ID', '0'));
    }

    private function userId(Request $request): int
    {
        return (int) $request->user()->getAuthIdentifier();
    }
}

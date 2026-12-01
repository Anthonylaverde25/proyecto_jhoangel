<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Application\Services\AiClientWriteJournal;
use App\Application\Services\AiWriteSubjects;
use App\Application\UseCases\BirthOrders\RegisterBirthsByAiUseCase;
use App\Core\Enums\AiWriteAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\BirthOrders\RegisterBirthsByAiRequest;
use App\Http\Support\AiClientOriginResolver;
use Illuminate\Http\JsonResponse;

/**
 * Calvings from an AI client (assistant, MCP, WhatsApp): dictated by the mother's tag, checked
 * before they are registered through the same path as "Registrar partos".
 */
class BirthOrderAiController extends Controller
{
    public function __construct(
        private readonly RegisterBirthsByAiUseCase $registerBirths,
        private readonly AiClientWriteJournal $journal,
        private readonly AiClientOriginResolver $origins,
    ) {
    }

    /**
     * `dry_run` answers what registering would do and writes nothing (no trace either); a
     * registration with a tag in doubt or a rule refused records nothing and answers 422.
     */
    public function births(RegisterBirthsByAiRequest $request): JsonResponse
    {
        $companyId = (int) $request->header('X-Company-ID');
        $userId = $request->user()?->id !== null ? (int) $request->user()->id : null;

        $dto = $request->toDto($companyId, $userId);
        $answer = $dto->dryRun
            ? ($this->registerBirths)($dto)
            : $this->journal->within(
                $this->origins->resolve($request),
                AiWriteAction::BIRTH_REGISTER,
                fn (): array => ($this->registerBirths)($dto),
                AiWriteSubjects::births(...),
            );

        if (!$dto->dryRun && !$answer['recorded']) {
            return response()->json([
                'message' => 'No se registró ningún parto: ' . implode(' ', array_column($answer['problems'], 'message')),
                'data' => $answer,
            ], 422);
        }

        return response()->json(['data' => $answer], $dto->dryRun ? 200 : 201);
    }
}

<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Application\Services\AiClientWriteJournal;
use App\Application\Services\AiWriteSubjects;
use App\Application\UseCases\Caravans\RegisterAbortionsByAiUseCase;
use App\Core\Enums\AiWriteAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\Caravans\RegisterAbortionsByAiRequest;
use App\Http\Support\AiClientOriginResolver;
use Illuminate\Http\JsonResponse;

/** Abortions from an AI client (assistant, MCP, WhatsApp), checked before they are registered. */
class AbortionAiController extends Controller
{
    public function __construct(
        private readonly RegisterAbortionsByAiUseCase $registerAbortions,
        private readonly AiClientWriteJournal $journal,
        private readonly AiClientOriginResolver $origins,
    ) {
    }

    /**
     * `dry_run` answers what registering would do and writes nothing (no trace either); a
     * registration with a doubt or a rule refused records nothing and answers 422.
     */
    public function __invoke(RegisterAbortionsByAiRequest $request): JsonResponse
    {
        $userId = $request->user()?->id !== null ? (int) $request->user()->id : null;
        $dto = $request->toDto((int) $request->header('X-Company-ID'), $userId);
        $answer = $dto->dryRun
            ? ($this->registerAbortions)($dto)
            : $this->journal->within(
                $this->origins->resolve($request),
                AiWriteAction::ABORTION_RECORD,
                fn (): array => ($this->registerAbortions)($dto),
                AiWriteSubjects::abortions(...),
            );

        if (!$dto->dryRun && !$answer['recorded']) {
            return response()->json([
                'message' => 'No se registró ningún aborto: ' . implode(' ', array_column($answer['problems'], 'message')),
                'data' => $answer,
            ], 422);
        }

        return response()->json(['data' => $answer], $dto->dryRun ? 200 : 201);
    }
}

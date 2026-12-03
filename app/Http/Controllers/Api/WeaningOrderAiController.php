<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Application\Services\AiClientWriteJournal;
use App\Application\Services\AiWriteSubjects;
use App\Application\UseCases\WeaningOrders\ExecuteWeaningOrderByAiUseCase;
use App\Application\UseCases\WeaningOrders\RegisterWeaningByAiUseCase;
use App\Core\Enums\AiWriteAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\WeaningOrders\ExecuteWeaningOrderByAiRequest;
use App\Http\Requests\WeaningOrders\RegisterWeaningByAiRequest;
use App\Http\Support\AiClientOriginResolver;
use Illuminate\Http\JsonResponse;

/**
 * Weanings from an AI client (assistant, MCP, WhatsApp), checked before they are recorded:
 * a weaning that already happened, or calves of an open order.
 */
class WeaningOrderAiController extends Controller
{
    public function __construct(
        private readonly RegisterWeaningByAiUseCase $registerWeaning,
        private readonly ExecuteWeaningOrderByAiUseCase $executeOrder,
        private readonly AiClientWriteJournal $journal,
        private readonly AiClientOriginResolver $origins,
    ) {
    }

    /** `dry_run` answers what registering would do and writes nothing; a doubt records nothing (422). */
    public function register(RegisterWeaningByAiRequest $request): JsonResponse
    {
        $dto = $request->toDto((int) $request->header('X-Company-ID'), $this->userId($request));
        $answer = $dto->dryRun
            ? ($this->registerWeaning)($dto)
            : $this->journal->within(
                $this->origins->resolve($request),
                AiWriteAction::WEANING_REGISTER,
                fn (): array => ($this->registerWeaning)($dto),
                AiWriteSubjects::weanings(...),
            );

        return $this->respond($answer, $dto->dryRun, 'No se registró el destete: ');
    }

    public function execute(ExecuteWeaningOrderByAiRequest $request): JsonResponse
    {
        $dto = $request->toDto((int) $request->header('X-Company-ID'), $this->userId($request));
        $answer = $dto->dryRun
            ? ($this->executeOrder)($dto)
            : $this->journal->within(
                $this->origins->resolve($request),
                AiWriteAction::WEANING_EXECUTE,
                fn (): array => ($this->executeOrder)($dto),
                AiWriteSubjects::weanings(...),
            );

        return $this->respond($answer, $dto->dryRun, 'No se destetó ninguna cría: ');
    }

    /** @param array<string, mixed> $answer */
    private function respond(array $answer, bool $dryRun, string $refused): JsonResponse
    {
        if (!$dryRun && !$answer['recorded']) {
            return response()->json([
                'message' => $refused . implode(' ', array_column($answer['problems'], 'message')),
                'data' => $answer,
            ], 422);
        }

        return response()->json(['data' => $answer], $dryRun ? 200 : 201);
    }

    private function userId(RegisterWeaningByAiRequest|ExecuteWeaningOrderByAiRequest $request): ?int
    {
        return $request->user()?->id !== null ? (int) $request->user()->id : null;
    }
}

<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Application\Services\AiClientWriteJournal;
use App\Application\Services\AiWriteSubjects;
use App\Application\UseCases\Caravans\TagCalvesByAiUseCase;
use App\Core\Enums\AiWriteAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\Caravans\TagCalvesByAiRequest;
use App\Http\Support\AiClientOriginResolver;
use Illuminate\Http\JsonResponse;

/**
 * "Caravanear crías" from an AI client (assistant, MCP, WhatsApp): each calf told by its mother,
 * checked before the tags are put through the same rules as the screen.
 */
class TagCalvesAiController extends Controller
{
    public function __construct(
        private readonly TagCalvesByAiUseCase $tagCalves,
        private readonly AiClientWriteJournal $journal,
        private readonly AiClientOriginResolver $origins,
    ) {
    }

    /**
     * `dry_run` answers what tagging would do and writes nothing (no trace either); a load with a
     * calf in doubt or a tag refused writes nothing and answers 422.
     */
    public function __invoke(TagCalvesByAiRequest $request): JsonResponse
    {
        $dto = $request->toDto((int) $request->header('X-Company-ID'));
        $answer = $dto->dryRun
            ? ($this->tagCalves)($dto)
            : $this->journal->within(
                $this->origins->resolve($request),
                AiWriteAction::CALF_TAG,
                fn (): array => ($this->tagCalves)($dto),
                AiWriteSubjects::calfTags(...),
            );

        if (!$dto->dryRun && !$answer['recorded']) {
            return response()->json([
                'message' => 'No se caravaneó ninguna cría: ' . implode(' ', array_column($answer['problems'], 'message')),
                'data' => $answer,
            ], 422);
        }

        return response()->json(['data' => $answer], $dto->dryRun ? 200 : 201);
    }
}

<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Application\Services\AiClientWriteJournal;
use App\Application\Services\AiWriteSubjects;
use App\Application\UseCases\Caravans\RecordAiWeighingUseCase;
use App\Core\Enums\AiWriteAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\Caravans\RecordAiWeighingRequest;
use App\Http\Support\AiClientOriginResolver;
use Illuminate\Http\JsonResponse;

class RecordAiWeighingController extends Controller
{
    public function __construct(
        private readonly RecordAiWeighingUseCase $recordAiWeighing,
        private readonly AiClientWriteJournal $journal,
        private readonly AiClientOriginResolver $origins,
    ) {
    }

    /** One control weighing of one caravan of the active company, on behalf of an AI client. */
    public function __invoke(RecordAiWeighingRequest $request, int $id): JsonResponse
    {
        $result = $this->journal->within(
            $this->origins->resolve($request),
            AiWriteAction::WEIGHING_RECORD,
            fn () => ($this->recordAiWeighing)($request->toDto($id)),
            AiWriteSubjects::weighing(...),
        );

        return response()->json(['data' => $result->toArray()], 201);
    }
}

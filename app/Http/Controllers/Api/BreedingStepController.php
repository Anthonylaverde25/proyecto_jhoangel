<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Application\Services\AiClientWriteJournal;
use App\Application\Services\AiWriteSubjects;
use App\Application\Services\BreedingStepReview;
use App\Application\UseCases\Batches\ListBreedingPendingUseCase;
use App\Application\UseCases\Batches\PassBatchToBreedingByAiUseCase;
use App\Application\UseCases\Batches\PassBatchToBreedingUseCase;
use App\Application\UseCases\BreedingSteps\PreviewBreedingStepVoidUseCase;
use App\Application\UseCases\BreedingSteps\VoidBreedingStepUseCase;
use App\Core\Enums\AiWriteAction;
use App\Core\Interfaces\IBreedingStepRepository;
use App\Http\Controllers\Api\Concerns\ResolvesActiveCompany;
use App\Http\Controllers\Controller;
use App\Http\Requests\Batches\PassBatchToBreedingByAiRequest;
use App\Http\Requests\Batches\PassBatchToBreedingRequest;
use App\Http\Support\AiClientOriginResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The pregnant females of a Recría batch: what is pending, what is asked, the step to Cría and its undo. */
final class BreedingStepController extends Controller
{
    use ResolvesActiveCompany;

    /** Recría batches with pregnant or calved females to decide on. */
    public function pending(ListBreedingPendingUseCase $pending): JsonResponse
    {
        return response()->json(['data' => $pending($this->activeCompanyId())]);
    }

    /** What is asked about one batch; null when it has nobody to pass. */
    public function show(int $id, BreedingStepReview $review): JsonResponse
    {
        return response()->json(['data' => $review->questionForBatch($id, $this->activeCompanyId())]);
    }

    public function store(PassBatchToBreedingRequest $request, int $id, PassBatchToBreedingUseCase $pass): JsonResponse
    {
        $userId = $request->user()?->id;

        return response()->json([
            'data' => $pass($request->toDto($id), $request->day(), now()->toDateString(), $this->activeCompanyId(), $userId !== null ? (int) $userId : null),
        ], 201);
    }

    /**
     * The same step dictated to an AI client. `dry_run` answers what is missing or what it would do and
     * writes nothing; recording with something missing or in doubt records nothing (422).
     */
    public function storeByAi(PassBatchToBreedingByAiRequest $request, int $id, PassBatchToBreedingByAiUseCase $pass, AiClientWriteJournal $journal, AiClientOriginResolver $origins): JsonResponse
    {
        $userId = $request->user()?->id;
        $run = fn (): array => $pass($request->said($id), $request->day(), now()->toDateString(), $request->dryRun(), $this->activeCompanyId(), $userId !== null ? (int) $userId : null);
        $answer = $request->dryRun()
            ? $run()
            : $journal->within($origins->resolve($request), AiWriteAction::BREEDING_STEP, $run, AiWriteSubjects::breedingStep(...));

        if (!$request->dryRun() && !$answer['recorded']) {
            $reasons = [...array_column($answer['problems'], 'message'), ...array_values($answer['question']['missing'] ?? [])];

            return response()->json(['message' => 'No se registró el paso a Cría: ' . implode(' ', $reasons), 'data' => $answer], 422);
        }

        return response()->json(['data' => $answer], $request->dryRun() ? 200 : 201);
    }

    /** Steps that still hold, into a batch or from the closing of an order: the ones that can be undone. */
    public function index(Request $request, IBreedingStepRepository $steps): JsonResponse
    {
        $of = $request->validate(['batch_id' => 'required_without:service_order_id|integer', 'service_order_id' => 'integer']);

        return response()->json(['data' => $steps->standing(
            $this->activeCompanyId(),
            isset($of['batch_id']) ? (int) $of['batch_id'] : null,
            isset($of['service_order_id']) ? (int) $of['service_order_id'] : null,
        )]);
    }

    public function voidPreview(int $id, PreviewBreedingStepVoidUseCase $preview): JsonResponse
    {
        return response()->json(['data' => $preview($id, $this->activeCompanyId())]);
    }

    /** «Deshacer paso a Cría». */
    public function void(Request $request, int $id, VoidBreedingStepUseCase $void): JsonResponse
    {
        $reason = $request->validate(['reason' => 'required|string|max:1000'], ['reason.required' => 'Indicá el motivo.'])['reason'];
        $userId = $request->user()?->id;

        return response()->json(['data' => $void($id, (string) $reason, $this->activeCompanyId(), $userId !== null ? (int) $userId : null)]);
    }
}

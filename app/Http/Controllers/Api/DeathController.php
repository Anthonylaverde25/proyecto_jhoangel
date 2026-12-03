<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Application\DTOs\Caravans\RegisterDeathDTO;
use App\Application\Services\AiClientWriteJournal;
use App\Application\Services\AiWriteSubjects;
use App\Application\Services\DeathBatchResolver;
use App\Application\UseCases\Caravans\RegisterAiDeathUseCase;
use App\Application\UseCases\Deaths\ListDeathsUseCase;
use App\Application\UseCases\Caravans\RegisterDeathUseCase;
use App\Core\Entities\BatchEntity;
use App\Core\Enums\AiWriteAction;
use App\Core\Interfaces\ICompanyContext;
use App\Core\Interfaces\IDeathCauseRepository;
use App\Http\Controllers\Controller;
use App\Http\Requests\Caravans\RegisterAiDeathRequest;
use App\Http\Requests\Caravans\RegisterDeathRequest;
use App\Http\Resources\CaravanResource;
use App\Http\Support\AiClientOriginResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * "Registrar muerte": the causes to choose from, the death batches the animal may go to, and the
 * registration itself.
 */
class DeathController extends Controller
{
    public function __construct(
        private readonly IDeathCauseRepository $causes,
        private readonly DeathBatchResolver $deathBatches,
        private readonly RegisterDeathUseCase $registerDeath,
        private readonly ICompanyContext $companyContext,
        private readonly RegisterAiDeathUseCase $registerAiDeath,
    ) {
    }

    public function causes(): JsonResponse
    {
        return response()->json(['data' => $this->causes->findActive()]);
    }

    /**
     * GET /deaths?from=&to=&batch_id=&cause_id=: one row per death, and the live heads of today.
     */
    public function index(Request $request, ListDeathsUseCase $listDeaths): JsonResponse
    {
        $validated = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'batch_id' => ['nullable', 'integer', 'min:1'],
            'cause_id' => ['nullable', 'integer', 'min:1'],
        ]);

        $result = $listDeaths(
            (int) $this->companyContext->getCompanyId(),
            $validated['from'] ?? null,
            $validated['to'] ?? null,
            isset($validated['batch_id']) ? (int) $validated['batch_id'] : null,
            isset($validated['cause_id']) ? (int) $validated['cause_id'] : null,
        );

        return response()->json([
            'data' => $result['deaths'],
            'live_heads' => $result['live_heads'],
            'from' => $result['from'],
            'to' => $result['to'],
        ]);
    }

    public function deathBatches(): JsonResponse
    {
        return response()->json([
            'data' => array_map(fn (BatchEntity $batch) => [
                'id' => $batch->getId(),
                'name' => $batch->getName(),
            ], $this->deathBatches->available()),
        ]);
    }

    public function store(RegisterDeathRequest $request): JsonResponse
    {
        $data = $request->validated();

        $dead = ($this->registerDeath)(new RegisterDeathDTO(
            caravanIds: array_map('intval', $data['caravan_ids']),
            deathDate: $data['death_date'],
            deathCauseId: (int) $data['death_cause_id'],
            observations: isset($data['observations']) && trim((string) $data['observations']) !== '' ? trim((string) $data['observations']) : null,
            deathBatchId: isset($data['death_batch_id']) ? (int) $data['death_batch_id'] : null,
            companyId: (int) $this->companyContext->getCompanyId(),
            userId: $request->user()?->id !== null ? (int) $request->user()->id : null
        ));

        return response()->json([
            'message' => count($dead) === 1 ? 'Muerte registrada.' : count($dead) . ' muertes registradas.',
            'data' => CaravanResource::collection($dead),
        ], 201);
    }

    /** The death of one caravan of the active company, on behalf of an AI client (see RestrictMcpTokenScope). */
    public function storeFromAi(
        RegisterAiDeathRequest $request,
        int $id,
        AiClientWriteJournal $journal,
        AiClientOriginResolver $origins,
    ): JsonResponse {
        $data = $request->validated();
        $observations = isset($data['observations']) ? trim((string) $data['observations']) : '';

        $result = $journal->within(
            $origins->resolve($request),
            AiWriteAction::DEATH_RECORD,
            fn () => ($this->registerAiDeath)(
                $id,
                (string) $data['death_date'],
                (int) $data['death_cause_id'],
                $observations !== '' ? $observations : null,
                isset($data['death_batch_id']) ? (int) $data['death_batch_id'] : null,
                (int) $this->companyContext->getCompanyId(),
                $request->user()?->id !== null ? (int) $request->user()->id : null,
            ),
            AiWriteSubjects::death(...),
        );

        return response()->json(['message' => 'Muerte registrada.', 'data' => $result->toArray()], 201);
    }
}

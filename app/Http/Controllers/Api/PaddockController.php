<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Application\Services\AiClientWriteJournal;
use App\Application\Services\AiWriteSubjects;
use App\Application\Services\BatchEmptyingForecast;
use App\Application\UseCases\Paddocks\PaddockUseCases;
use App\Core\Entities\BatchPaddockStayEntity;
use App\Core\Entities\PaddockEntity;
use App\Core\Enums\AiWriteAction;
use App\Core\Enums\PaddockStaySource;
use App\Core\ValueObjects\PaddockBatch;
use App\Core\ValueObjects\PaddockMovePreview;
use App\Core\ValueObjects\PaddockOccupancy;
use App\Http\Controllers\Api\Concerns\ResolvesActiveCompany;
use App\Application\UseCases\ServiceIncidents\ListServiceIncidentsUseCase;
use App\Http\Controllers\Controller;
use App\Http\Requests\Paddocks\BringBatchesToPaddockRequest;
use App\Http\Requests\Paddocks\MoveBatchToPaddockRequest;
use App\Http\Requests\Paddocks\PaddockMovementForecastRequest;
use App\Http\Requests\Paddocks\RotatePaddockRequest;
use App\Http\Requests\Paddocks\SetPaddockActiveRequest;
use App\Http\Requests\Paddocks\StorePaddockRequest;
use App\Http\Resources\PaddockMovePreviewResource;
use App\Http\Resources\PaddockOccupancyResource;
use App\Http\Resources\PaddockResource;
use App\Http\Resources\PaddockStayResource;
use App\Http\Support\AiClientOriginResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Paddocks (catalog in Configuración → Hacienda) and where the batches are (Hacienda): moving a
 * batch, rotating a paddock, occupancy and history.
 */
class PaddockController extends Controller
{
    use ResolvesActiveCompany;

    public function __construct(
        private readonly PaddockUseCases $paddocks,
        private readonly AiClientWriteJournal $journal,
        private readonly AiClientOriginResolver $origins,
    ) {
    }

    public function index(Request $request): JsonResponse
    {
        $list = ($this->paddocks->list)($this->activeCompanyId(), $request->boolean('active'));

        return response()->json(array_map(fn (PaddockEntity $p) => (new PaddockResource($p))->toArray($request), $list));
    }

    public function store(StorePaddockRequest $request): JsonResponse
    {
        $paddock = ($this->paddocks->create)(
            $this->activeCompanyId(),
            (string) $request->validated('name'),
            $request->validated('code'),
            $request->areaHa(),
            $request->kind(),
            $request->validated('notes'),
        );

        return response()->json((new PaddockResource($paddock))->toArray($request), 201);
    }

    public function update(StorePaddockRequest $request, int $id): JsonResponse
    {
        $paddock = ($this->paddocks->update)(
            $id,
            $this->activeCompanyId(),
            (string) $request->validated('name'),
            $request->validated('code'),
            $request->areaHa(),
            $request->kind(),
            $request->validated('notes'),
        );

        return response()->json((new PaddockResource($paddock))->toArray($request));
    }

    public function setActive(SetPaddockActiveRequest $request, int $id): JsonResponse
    {
        $paddock = ($this->paddocks->setActive)($id, $this->activeCompanyId(), (bool) $request->validated('is_active'));

        return response()->json((new PaddockResource($paddock))->toArray($request));
    }

    public function occupancy(Request $request, ListServiceIncidentsUseCase $incidents): JsonResponse
    {
        $result = ($this->paddocks->occupancy)($this->activeCompanyId());

        // Open crossings (P13/P16) are shown on the paddock where they happened.
        $byPaddock = [];
        foreach ($incidents($this->activeCompanyId(), null, true) as $incident) {
            if ($incident['paddock'] !== null) {
                // The same row as /service-incidents: the card acts on it as it does anywhere else.
                $byPaddock[$incident['paddock']['id']][] = $incident;
            }
        }

        return response()->json([
            'paddocks' => array_map(
                fn (PaddockOccupancy $o) => (new PaddockOccupancyResource($o))->toArray($request) + ['open_incidents' => $byPaddock[$o->paddock->id] ?? []],
                $result['paddocks']
            ),
            'without_paddock' => array_map($this->looseBatch(...), $result['without_paddock']),
            'empty_without_paddock' => array_map($this->looseBatch(...), $result['empty_without_paddock']),
        ]);
    }

    /** Which batch a movement leaves empty and which destination is in no paddock (P7). */
    public function movementForecast(PaddockMovementForecastRequest $request, BatchEmptyingForecast $forecast): JsonResponse
    {
        $result = $forecast($request->ids('caravan_ids'), $request->ids('destination_batch_ids'), $this->activeCompanyId());

        return response()->json(['notices' => $result->notices, 'prompts' => $result->prompts]);
    }

    public function paddockHistory(Request $request, int $id): JsonResponse
    {
        return $this->stays($request, ($this->paddocks->paddockHistory)($id, $this->activeCompanyId()));
    }

    public function batchHistory(Request $request, int $id): JsonResponse
    {
        return $this->stays($request, ($this->paddocks->batchHistory)($id, $this->activeCompanyId()));
    }

    public function previewMove(MoveBatchToPaddockRequest $request, int $id): JsonResponse
    {
        $date = (string) $request->validated('date');
        $companyId = $this->activeCompanyId();
        $move = ($this->paddocks->previewMove)($id, $request->paddockId(), $date, $companyId, $request->joinOrderId());

        return response()->json([
            ...(new PaddockMovePreviewResource($move))->toArray($request),
            'place_review' => ($this->paddocks->reviewPlace)([$id], $request->paddockId(), $date, $companyId, $request->bullsGo(), $request->includedBatchIds(), $request->joinOrderId()),
        ]);
    }

    public function move(MoveBatchToPaddockRequest $request, int $id): JsonResponse
    {
        $move = $this->writeMove($request, $id, $request->source());

        return response()->json((new PaddockMovePreviewResource($move))->toArray($request));
    }

    /** An AI channel moves a batch: `dry_run` is its review step, the write is journaled with its channel. */
    public function aiMove(MoveBatchToPaddockRequest $request, int $id): JsonResponse
    {
        $date = (string) $request->validated('date');
        $companyId = $this->activeCompanyId();
        if ($request->dryRun()) {
            $review = ($this->paddocks->reviewPlace)([$id], $request->paddockId(), $date, $companyId, $request->bullsGo(), $request->includedBatchIds(), $request->joinOrderId());

            return $this->moves($request, [($this->paddocks->previewMove)($id, $request->paddockId(), $date, $companyId, $request->joinOrderId())], 200, $review);
        }
        $moves = $this->journal->within(
            $this->origins->resolve($request),
            AiWriteAction::PADDOCK_MOVE,
            fn (): array => [$this->writeMove($request, $id, PaddockStaySource::AI)],
            AiWriteSubjects::paddockMoves(...),
        );

        return $this->moves($request, $moves, 201);
    }

    public function previewRotation(RotatePaddockRequest $request, int $id): JsonResponse
    {
        $moves = ($this->paddocks->previewRotation)($id, (int) $request->validated('to_paddock_id'), $request->batchIds(), (string) $request->validated('date'), $this->activeCompanyId(), $request->joinOrderId());

        return $this->moves($request, $moves, 200, $this->rotationReview($request, $moves));
    }

    public function rotate(RotatePaddockRequest $request, int $id): JsonResponse
    {
        $moves = $this->writeRotation($request, $id, PaddockStaySource::PADDOCK_ROTATION);

        return $this->moves($request, $moves);
    }

    /** Batches that are in no paddock enter this one together: what it would do, with the place review. */
    public function previewBring(BringBatchesToPaddockRequest $request, int $id): JsonResponse
    {
        $date = (string) $request->validated('date');
        $companyId = $this->activeCompanyId();
        $moves = ($this->paddocks->previewBring)($id, $request->batchIds(), $date, $companyId, $request->joinOrderId());
        $review = ($this->paddocks->reviewPlace)($request->batchIds(), $id, $date, $companyId, $request->bullsGo(), $request->includedBatchIds(), $request->joinOrderId());

        return $this->moves($request, $moves, 200, $review);
    }

    public function bring(BringBatchesToPaddockRequest $request, int $id): JsonResponse
    {
        $moves = ($this->paddocks->bring)(
            $id,
            $request->batchIds(),
            (string) $request->validated('date'),
            $this->activeCompanyId(),
            $this->userId($request),
            $request->bullsGo(),
            $request->placeDecisions(),
            $request->joinOrderId(),
            $request->bullIdsGoing(),
        );

        return $this->moves($request, $moves);
    }

    /** An AI channel rotates a paddock: same review step and journal as aiMove. */
    public function aiRotate(RotatePaddockRequest $request, int $id): JsonResponse
    {
        $to = (int) $request->validated('to_paddock_id');
        $date = (string) $request->validated('date');
        $companyId = $this->activeCompanyId();
        if ($request->dryRun()) {
            $moves = ($this->paddocks->previewRotation)($id, $to, $request->batchIds(), $date, $companyId, $request->joinOrderId());

            return $this->moves($request, $moves, 200, $this->rotationReview($request, $moves));
        }
        $moves = $this->journal->within(
            $this->origins->resolve($request),
            AiWriteAction::PADDOCK_ROTATE,
            fn (): array => $this->writeRotation($request, $id, PaddockStaySource::AI),
            AiWriteSubjects::paddockMoves(...),
        );

        return $this->moves($request, $moves, 201);
    }

    /** @return array{id: int, name: string, type_code: string|null, heads: int} */
    private function looseBatch(PaddockBatch $batch): array
    {
        return ['id' => $batch->id, 'name' => $batch->name, 'type_code' => $batch->typeCode, 'heads' => $batch->heads];
    }

    /** @param list<BatchPaddockStayEntity> $stays */
    private function stays(Request $request, array $stays): JsonResponse
    {
        return response()->json(array_map(fn (BatchPaddockStayEntity $s) => (new PaddockStayResource($s))->toArray($request), $stays));
    }

    /** @param list<PaddockMovePreview> $moves */
    /**
     * @param list<PaddockMovePreview> $moves
     * @param array<string, mixed>|null $placeReview sent with a preview only
     */
    private function moves(Request $request, array $moves, int $status = 200, ?array $placeReview = null): JsonResponse
    {
        $body = ['moves' => array_map(fn (PaddockMovePreview $m) => (new PaddockMovePreviewResource($m))->toArray($request), $moves)];
        if ($status === 200) {
            $body['place_review'] = $placeReview;
        }

        return response()->json($body, $status);
    }

    /** A move with the answers of its place review when the client sends them (screen, AI); without, as before. */
    private function writeMove(MoveBatchToPaddockRequest $request, int $batchId, PaddockStaySource $source): PaddockMovePreview
    {
        $date = (string) $request->validated('date');
        $companyId = $this->activeCompanyId();
        $userId = $this->userId($request);

        return $request->answersPlaceReview()
            ? ($this->paddocks->moveReviewed)($batchId, $request->paddockId(), $date, $companyId, $userId, $source, $request->bullsGo(), $request->placeDecisions(), $request->joinOrderId(), $request->bullIdsGoing())
            : ($this->paddocks->move)($batchId, $request->paddockId(), $date, $companyId, $userId, $source, $request->bullsGo(), true, [], $request->joinOrderId(), $request->bullIdsGoing());
    }

    /** @return list<PaddockMovePreview> */
    private function writeRotation(RotatePaddockRequest $request, int $fromPaddockId, PaddockStaySource $source): array
    {
        $to = (int) $request->validated('to_paddock_id');
        $date = (string) $request->validated('date');
        $companyId = $this->activeCompanyId();
        $userId = $this->userId($request);

        return $request->answersPlaceReview()
            ? ($this->paddocks->rotateReviewed)($fromPaddockId, $to, $request->batchIds(), $date, $companyId, $userId, $source, $request->bullsGo(), $request->placeDecisions(), $request->joinOrderId(), $request->bullIdsGoing())
            : ($this->paddocks->rotate)($fromPaddockId, $to, $request->batchIds(), $date, $companyId, $userId, $source, $request->bullsGo(), [], $request->joinOrderId(), $request->bullIdsGoing());
    }

    /**
     * @param list<PaddockMovePreview> $moves
     * @return array<string, mixed>|null
     */
    private function rotationReview(RotatePaddockRequest $request, array $moves): ?array
    {
        return ($this->paddocks->reviewPlace)(
            array_map(static fn (PaddockMovePreview $m): int => $m->batch->id, $moves),
            (int) $request->validated('to_paddock_id'),
            (string) $request->validated('date'),
            $this->activeCompanyId(),
            $request->bullsGo(),
            $request->includedBatchIds(),
            $request->joinOrderId(),
        );
    }

    private function userId(Request $request): ?int
    {
        return $request->user()?->id !== null ? (int) $request->user()->id : null;
    }
}

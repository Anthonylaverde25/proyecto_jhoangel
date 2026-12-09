<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Application\DTOs\CreateBatchDTO;
use App\Application\DTOs\ServiceOrders\StartBatchServiceOrderDTO;
use App\Application\DTOs\Batches\AssignExternalCaravansToOwnBatchDTO;
use App\Application\UseCases\Batches\BatchUseCases;
use App\Application\UseCases\Stock\StockUseCases;
use App\Http\Controllers\Api\Concerns\ResolvesActiveCompany;
use App\Core\Interfaces\ICompanyContext;
use App\Core\Interfaces\IEntryOrderRepository;
use App\Http\Controllers\Controller;
use App\Http\Resources\BatchOverviewResource;
use App\Http\Resources\BatchResource;
use App\Http\Resources\BatchWeightResource;
use App\Http\Resources\ServiceOrderResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use App\Http\Requests\Batches\CreateBatchRequest;
use App\Http\Requests\Batches\StartBatchServiceRequest;
use App\Http\Requests\Batches\ChangeBatchActivityRequest;
use App\Http\Requests\Batches\ChangeBatchManagementRequest;
use App\Http\Requests\AssignExternalCaravansToOwnBatchRequest;

class BatchController extends Controller
{
    use ResolvesActiveCompany;

    public function __construct(
        private readonly BatchUseCases $batch
    ) {
    }

    /**
     * Lista el historial de pesos de un lote.
     */
    public function getWeightHistory(int $id): JsonResponse
    {
        $weights = ($this->batch->getWeights)($id);

        return response()->json(BatchWeightResource::collection($weights));
    }

    /** One row per day a category of the batch was weighed: the curve of a mixed batch. */
    public function getCategoryWeightSeries(int $id): JsonResponse
    {
        return response()->json(($this->batch->categoryWeightSeries)($id));
    }

    /**
     * Lista todos los lotes, opcionalmente filtrados por granja, tipo o alcance (own | external).
     */
    public function index(Request $request, IEntryOrderRepository $entryOrders, ICompanyContext $companyContext): JsonResponse
    {
        $farmId = $request->query('farm_id') ? (int) $request->query('farm_id') : null;
        $batchType = $request->query('batch_type') ? (string) $request->query('batch_type') : null;
        $scope = $request->query('scope') ? (string) $request->query('scope') : null;
        $paddock = $request->query('paddock_id') !== null ? (string) $request->query('paddock_id') : null;
        $entities = ($this->batch->list)($farmId, $batchType, $scope, $paddock);

        // The external batches born from an entry order show it ("En espera de DTE", 38/40),
        // read in one query for the whole list.
        $summaries = $entryOrders->summariesByBatch(
            array_values(array_filter(array_map(fn ($e) => $e->getProviderId() !== null ? $e->getId() : null, $entities))),
            (int) $companyContext->getCompanyId()
        );
        // The own batches show the purchases that bring animals to them, and their head pending identification.
        $incoming = $entryOrders->incomingSummariesByBatch(
            array_values(array_filter(array_map(fn ($e) => $e->getProviderId() === null ? $e->getId() : null, $entities))),
            (int) $companyContext->getCompanyId()
        );

        return response()->json(array_map(
            fn ($entity) => (new BatchResource($entity))
                ->withEntryOrder($summaries[$entity->getId()] ?? null)
                ->withIncomingEntryOrders($incoming[$entity->getId()] ?? [])
                ->resolve($request),
            $entities
        ));
    }


    public function store(CreateBatchRequest $request): JsonResponse
    {
        \Illuminate\Support\Facades\Log::info('Store batch request data', [
            'headers' => $request->headers->all(),
            'data' => $request->all(),
        ]);

        try {
            $validated = $request->validated();
        } catch (\Illuminate\Validation\ValidationException $e) {
            \Illuminate\Support\Facades\Log::error('Validation failed for batch creation', [
                'errors' => $e->errors(),
            ]);
            throw $e;
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('Unexpected error in batch validation phase', [
                'message' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);
            throw $e;
        }

        try {
            $dto = CreateBatchDTO::fromArray([...$validated, 'user_id' => $request->user()?->id]);
            $entity = ($this->batch->create)($dto);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('Unexpected error in batch creation execution', [
                'message' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);
            throw $e;
        }

        return response()->json(
            new BatchResource($entity),
            201
        );
    }

    public function show(int $id, IEntryOrderRepository $entryOrders, ICompanyContext $companyContext): JsonResponse
    {
        $entity = ($this->batch->find)($id);

        if (!$entity) {
            return response()->json(['message' => 'Lote no encontrado'], 404);
        }

        $summary = $entryOrders->summariesByBatch([(int) $entity->getId()], (int) $companyContext->getCompanyId());
        $incoming = $entity->getProviderId() === null
            ? $entryOrders->incomingSummariesByBatch([(int) $entity->getId()], (int) $companyContext->getCompanyId())
            : [];

        return response()->json((new BatchResource($entity))
            ->withEntryOrder($summary[$entity->getId()] ?? null)
            ->withIncomingEntryOrders($incoming[$entity->getId()] ?? []));
    }

    /**
     * What the batch received and what it cost, per operation and per head (stock B2, plan 5.7).
     */
    public function consumptionHistory(int $id, StockUseCases $stock): JsonResponse
    {
        return response()->json(($stock->batchHistory)($id, $this->activeCompanyId()));
    }

    /**
     * Composition, reproductive state and alerts of a batch, for its detail page.
     */
    public function overview(int $id): JsonResponse
    {
        $overview = ($this->batch->overview)($id);

        if ($overview === null) {
            return response()->json(['message' => 'Lote no encontrado'], 404);
        }

        return response()->json((new BatchOverviewResource($overview))->resolve());
    }

    public function changeActivity(ChangeBatchActivityRequest $request, int $id): JsonResponse
    {
        $validated = $request->validated();

        $weight = isset($validated['weight']) ? (float) $validated['weight'] : null;

        $entity = ($this->batch->changeActivity)($id, (int) $validated['activity_id'], $weight);

        return response()->json(new BatchResource($entity));
    }

    /**
     * Cambia el sistema de manejo del lote (corral o extensivo).
     *
     * A diferencia del par (actividad, tipo), esta bandera es mutable y su cambio
     * no mueve hacienda: no toca tipo, actividad, animales ni pesos.
     */
    public function changeManagement(ChangeBatchManagementRequest $request, int $id): JsonResponse
    {
        $entity = ($this->batch->changeManagement)($id, (bool) $request->validated()['is_confined']);

        return response()->json(new BatchResource($entity));
    }

    /**
     * Obtiene o aprovisiona el Lote Reserva del Sistema (Lote Reserva | Animales Apartados).
     */
    public function reserve(): JsonResponse
    {
        $entity = ($this->batch->getOrCreateReserve)();

        return response()->json(new BatchResource($entity));
    }

    /**
     * Asigna caravanas desde lotes externos a un lote propio de la empresa.
     */
    public function assignExternalToOwn(
        AssignExternalCaravansToOwnBatchRequest $request,
        ICompanyContext $companyContext
    ): JsonResponse {
        $dto = new AssignExternalCaravansToOwnBatchDTO(
            caravanIds: $request->input('caravan_ids'),
            targetBatchId: (int) $request->input('target_batch_id'),
            companyId: $companyContext->getCompanyId(),
            entryDate: $request->input('entry_date'),
            observations: $request->input('observations')
        );

        $result = ($this->batch->assignExternalToOwn)($dto);

        return response()->json([
            'success' => true,
            'message' => "Se han asignado exitosamente {$result['transferred']} caravanas al lote propio.",
            'data' => $result
        ], 200);
    }

    /**
     * Service history of a batch (every service it went through, newest first).
     */
    public function serviceOrders(Request $request, int $id): JsonResponse
    {
        $companyId = (int) $request->header('X-Company-ID');
        if ($companyId === 0) {
            $companyId = (int) (auth()->user()?->company_id ?? 1);
        }

        $orders = ($this->batch->listServiceOrders)($id, $companyId);

        return response()->json(ServiceOrderResource::collection($orders));
    }

    /**
     * Inicia un servicio de entore a partir de un lote propio existente de actividad Cría.
     */
    public function startService(StartBatchServiceRequest $request, int $id): JsonResponse
    {
        $companyId = (int) $request->header('X-Company-ID');
        if ($companyId === 0) {
            $companyId = (int) (auth()->user()?->company_id ?? 1);
        }
        $userId = (int) (auth('sanctum')->id() ?? auth()->id() ?? 1);

        $validated = $request->validated();
        $validated['batch_id'] = $id;
        $validated['company_id'] = $companyId;
        $validated['user_id'] = $userId;

        $dto = StartBatchServiceOrderDTO::fromArray($validated);

        try {
            $serviceOrderEntity = ($this->batch->startService)($dto);
        } catch (\App\Core\Exceptions\DomainException $e) {
            return response()->json([
                'message' => $e->getMessage(),
            ], 422);
        }

        return response()->json(
            new ServiceOrderResource($serviceOrderEntity),
            201
        );
    }
}



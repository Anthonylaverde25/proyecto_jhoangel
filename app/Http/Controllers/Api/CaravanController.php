<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Application\DTOs\Caravans\UpdateBreedingEligibilityDTO;
use App\Http\Requests\Caravans\UpdateBreedingEligibilityRequest;
use App\Application\DTOs\RegisterCaravanDTO;
use App\Application\UseCases\Caravans\CaravanUseCases;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use App\Http\Resources\CaravanDatasheetResource;
use App\Http\Resources\CaravanResource;
use App\Http\Resources\CaravanMovementResource;
use App\Http\Resources\CaravanWeightResource;
use App\Application\DTOs\RecordCaravanWeightDTO;
use App\Application\DTOs\BulkRecordCaravanWeightDTO;
use App\Core\Enums\AnimalSex;
use App\Http\Requests\Caravans\UpsertCaravanRequest;
use App\Http\Requests\Caravans\RecordCaravanWeightRequest;
use App\Http\Requests\Caravans\BulkStoreCaravanRequest;
use App\Http\Requests\Caravans\BulkRecordWeightRequest;
use App\Application\DTOs\BulkTransferCaravansDTO;
use App\Http\Requests\Caravans\BulkTransferCaravansRequest;
use App\Application\UseCases\Caravans\BulkTransferCaravansUseCase;
use App\Application\UseCases\Caravans\PaginateCaravansSummaryUseCase;
use App\Http\Resources\CaravanSummaryResource;
use App\Core\Enums\GestationStatus;
use App\Core\ValueObjects\CaravanSummaryCriteria;


class CaravanController extends Controller
{
    public function __construct(
        private readonly CaravanUseCases $caravan,
        private readonly \App\Application\UseCases\Caravans\BulkRegisterBirthUseCase $bulkRegisterBirth,
        private readonly \App\Application\UseCases\Caravans\RegisterGestationLossUseCase $registerGestationLoss,
        private readonly \App\Application\UseCases\Caravans\RegisterGestationDiagnosisUseCase $registerGestationDiagnosis,
        private readonly \App\Application\UseCases\Caravans\BulkRegisterGestationDiagnosisUseCase $bulkRegisterGestationDiagnosis,
        private readonly BulkTransferCaravansUseCase $bulkTransferCaravans,
        private readonly PaginateCaravansSummaryUseCase $paginateCaravansSummary
    ) {
    }


    /**
     * One animal's record by id. 404 when it does not exist or belongs to another company.
     */
    public function show(int $id, \App\Application\Services\CaravanBreedDescriber $breeds): JsonResponse
    {
        $entity = ($this->caravan->show)($id);

        if ($entity === null) {
            return response()->json(['message' => 'Caravana no encontrada.'], 404);
        }

        // The breed with its composition and where it comes from (D11), for the record and the AI.
        return response()->json(['data' => (new CaravanResource($entity))->resolve() + [
            'breed_composition' => $breeds->describe([$id])[$id] ?? null,
        ]]);
    }

    /**
     * Consolidated technical datasheet for one animal. 404 when it does not exist or belongs to another company.
     */
    public function datasheet(int $id): JsonResponse
    {
        $datasheet = ($this->caravan->datasheet)($id);

        if ($datasheet === null) {
            return response()->json(['message' => 'Caravana no encontrada.'], 404);
        }

        return response()->json(['data' => new CaravanDatasheetResource($datasheet)]);
    }

    /**
     * A female's reproductive history (services with their verdict, pregnancies with how they
     * ended) next to her state today.
     */
    public function reproductiveHistory(
        int $id,
        \App\Application\UseCases\Caravans\GetReproductiveHistoryUseCase $useCase
    ): JsonResponse {
        $history = $useCase($id);

        if ($history === null) {
            return response()->json(['message' => 'Caravana no encontrada.'], 404);
        }

        return response()->json(['data' => $history]);
    }

    /**
     * Lista todas las caravanas registradas según su alcance (own | external | all).
     */
    public function index(\Illuminate\Http\Request $request): JsonResponse
    {
        $scope = (string) $request->query('scope', 'own');
        $entities = ($this->caravan->list)($scope);
        
        return response()->json(
            CaravanResource::collection($entities)
        );
    }

    /**
     * Lista paginada y ligera de caravanas para vistas de inventario y tablas de alto rendimiento.
     */
    public function summary(\Illuminate\Http\Request $request, \App\Application\Services\CaravanBreedDescriber $breeds): JsonResponse
    {
        $batchId = $request->query('batch_id');
        $search = $request->query('search');
        $sex = $request->query('sex');
        $sort = $request->query('sort');
        $categoryId = (int) $request->query('category_id', 0);

        $result = ($this->paginateCaravansSummary)(new CaravanSummaryCriteria(
            scope: (string) $request->query('scope', 'own'),
            batchId: is_string($batchId) && $batchId !== '' ? $batchId : null,
            search: $search ? (string) $search : null,
            sex: $sex ? (string) $sex : null,
            sort: $sort ? (string) $sort : null,
            page: (int) $request->query('page', 1),
            perPage: (int) $request->query('per_page', 25),
            categoryId: $categoryId > 0 ? $categoryId : null,
            gestation: GestationStatus::tryFrom((string) $request->query('gestation', '')),
        ));

        $count = count($result->items);
        $from = $count > 0 ? ($result->page - 1) * $result->perPage + 1 : null;

        // The composition of each animal of the page, in one read (padrón, D11).
        $rows = CaravanSummaryResource::collection($result->items)->resolve($request);
        $described = $breeds->describe(array_map(static fn (array $row): int => (int) $row['id'], $rows));
        $rows = array_map(static function (array $row) use ($described): array {
            $breed = $described[(int) $row['id']] ?? null;
            $main = $breed['shares'][0] ?? null;

            return $row + [
                'breed_source' => $breed['breed_source'] ?? null,
                'breed_composition_text' => $breed['text'] ?? null,
                'breed_main_percent' => $main !== null && $main['breed_id'] !== null ? $main['percent'] : null,
                'breed_main_name' => $main !== null && $main['breed_id'] !== null ? $main['breed_name'] : null,
                'breed_by_threshold' => $breed['by_threshold'] ?? false,
            ];
        }, $rows);

        return response()->json([
            'data' => $rows,
            'meta' => [
                'current_page' => $result->page,
                'last_page'    => $result->lastPage(),
                'per_page'     => $result->perPage,
                'total'        => $result->total,
                'from'         => $from,
                'to'           => $from !== null ? $from + $count - 1 : null,
            ],
        ]);
    }


    /**
     * Realiza un Upsert de una caravana.
     * Si la identificación existe, actualiza. Si no, crea.
     */
    public function upsert(UpsertCaravanRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $dto = new RegisterCaravanDTO(
            identification: $validated['identification'],
            sex: isset($validated['sex']) ? AnimalSex::from($validated['sex']) : null,
            category: $validated['category'] ?? null,
            teeth: (int) $validated['teeth'],
            entryWeight: isset($validated['entry_weight']) ? (float) $validated['entry_weight'] : null,
            breed: $validated['breed'] ?? null,
            breedId: isset($validated['breed_id']) ? (int) $validated['breed_id'] : null,
            batchId: isset($validated['batch_id']) ? (int) $validated['batch_id'] : null,
            farmId: isset($validated['farm_id']) ? (int) $validated['farm_id'] : null,
            isEmpty: isset($validated['is_empty']) ? (bool) $validated['is_empty'] : null,
            gestationStage: $validated['gestation_stage'] ?? null,
            gestationMonths: isset($validated['gestation_months']) ? (float) $validated['gestation_months'] : null,
            categoryId: isset($validated['category_id']) ? (int) $validated['category_id'] : null,
            subcategoryId: isset($validated['subcategory_id']) ? (int) $validated['subcategory_id'] : null,
            entryDate: $validated['entry_date'] ?? null
        );

        $result = ($this->caravan->upsert)($dto);

        return response()->json([
            'action' => $result->action,
            'id'     => $result->id,
            'warnings' => $result->warnings,
        ], $result->action === 'created' ? 201 : 200);
    }

    /**
     * Registra un nuevo pesaje para una caravana específica.
     */
    public function recordWeight(RecordCaravanWeightRequest $request, int $id): JsonResponse
    {
        $validated = $request->validated();

        $dto = RecordCaravanWeightDTO::fromArray(['caravan_id' => $id] + $validated);

        ($this->caravan->recordWeight)($dto);

        return response()->json(['message' => 'Pesaje registrado correctamente'], 201);
    }

    /**
     * Lista el historial de pesajes de una caravana.
     */
    public function listWeights(int $id): JsonResponse
    {
        $weights = ($this->caravan->listWeights)($id);

        return response()->json(
            CaravanWeightResource::collection($weights)
        );
    }

    /**
     * Obtiene el historial de movimientos de una caravana.
     */
    public function movements(int $id): JsonResponse
    {
        $entities = $this->caravan->movements->execute($id);

        return response()->json(
            CaravanMovementResource::collection($entities)
        );
    }

    /**
     * Obtiene todos los movimientos recientes del sistema (auditoría global).
     */
    public function allMovements(): JsonResponse
    {
        $entities = $this->caravan->movements->execute();

        return response()->json(
            CaravanMovementResource::collection($entities)
        );
    }

    /**
     * Registro masivo de caravanas.
     */
    public function bulkStore(BulkStoreCaravanRequest $request): JsonResponse
    {
        $dtos = array_map(function ($data) {
            return new RegisterCaravanDTO(
                identification: $data['identification'],
                sex: isset($data['sex']) ? AnimalSex::from($data['sex']) : null,
                category: $data['category'] ?? null,
                teeth: (int) $data['teeth'],
                entryWeight: isset($data['entry_weight']) ? (float) $data['entry_weight'] : null,
                breed: $data['breed'] ?? null,
                breedId: isset($data['breed_id']) ? (int) $data['breed_id'] : null,
                batchId: isset($data['batch_id']) ? (int) $data['batch_id'] : null,
                farmId: isset($data['farm_id']) ? (int) $data['farm_id'] : null,
                isEmpty: isset($data['is_empty']) ? (bool) $data['is_empty'] : null,
                gestationStage: $data['gestation_stage'] ?? null,
                gestationMonths: isset($data['gestation_months']) ? (float) $data['gestation_months'] : null,
                categoryId: isset($data['category_id']) ? (int) $data['category_id'] : null,
                subcategoryId: isset($data['subcategory_id']) ? (int) $data['subcategory_id'] : null,
                entryDate: isset($data['entry_date']) ? (string) $data['entry_date'] : null
            );
        }, $request->input('caravans'));

        $warnings = ($this->caravan->bulk)($dtos);

        return response()->json(['message' => 'Caravanas procesadas correctamente', 'warnings' => $warnings], 201);
    }

    /**
     * Registro masivo de pesajes para múltiples caravanas.
     */
    public function bulkRecordWeights(BulkRecordWeightRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $weightDtos = array_map(
            static fn (array $data): RecordCaravanWeightDTO => RecordCaravanWeightDTO::fromArray($data),
            $validated['weights']
        );

        $dto = new BulkRecordCaravanWeightDTO($weightDtos);

        ($this->caravan->bulkRecordWeights)($dto);

        return response()->json(['message' => 'Pesajes masivos registrados correctamente'], 201);
    }

    /**
     * Registro masivo de partos.
     */
    public function bulkBirth(\App\Http\Requests\Caravans\BulkBirthRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $dtos = array_map(function ($data) {
            return \App\Application\DTOs\RegisterBirthDTO::fromArray($data);
        }, $validated['births']);

        $entities = ($this->bulkRegisterBirth)($dtos);

        return response()->json(
            CaravanResource::collection($entities),
            201
        );
    }

    /**
     * Registra una pérdida gestacional.
     */
    public function gestationLoss(\App\Http\Requests\Caravans\GestationLossRequest $request, int $id): JsonResponse
    {
        $validated = $request->validated();

        $entity = ($this->registerGestationLoss)(
            caravanId: $id,
            lossReasonId: (int) $validated['loss_reason_id'],
            lossNotes: $validated['loss_notes'] ?? null,
            lossDate: $validated['loss_date'],
            actionUserId: $request->user()?->id
        );

        return response()->json(
            new CaravanResource($entity)
        );
    }

    /**
     * Registra un aborto para una caravana preñada, con opción de pasar a vaca si es vaquillona.
     */
    public function abortion(
        \App\Http\Requests\Caravans\RegisterAbortionRequest $request,
        int $id,
        \App\Application\UseCases\Caravans\RegisterAbortionUseCase $useCase,
        \App\Core\Interfaces\ICompanyContext $companyContext
    ): JsonResponse {
        $companyId = (int) ($companyContext->getCompanyId() ?: $request->header('X-Company-ID'));

        $dto = new \App\Application\DTOs\Caravans\RegisterAbortionDTO(
            caravanId: $id,
            companyId: $companyId,
            userId: $request->user()?->id ? (int) $request->user()->id : null,
            abortedOn: (string) $request->validated('aborted_on'),
            notes: $request->validated('notes'),
            becomesCow: (bool) $request->validated('becomes_cow', false),
            gestationMonths: $request->validated('gestation_months') !== null ? (float) $request->validated('gestation_months') : null
        );

        $entity = $useCase($dto);

        return response()->json(new CaravanResource($entity), 200);
    }

    /**
     * Registra un diagnóstico gestacional (tacto / ecografía) para una caravana.
     */
    public function registerGestationDiagnosis(
        \App\Http\Requests\Caravans\GestationDiagnosisRequest $request,
        int $id
    ): JsonResponse {
        $validated = $request->validated();
        $validated['caravan_id'] = $id;
        $validated['user_id'] = $request->user()?->id;

        $companyId = (int) $request->header('X-Company-ID');

        try {
            $dto = \App\Application\DTOs\RegisterGestationDiagnosisDTO::fromArray($validated);
            $result = ($this->registerGestationDiagnosis)($dto, $companyId);

            return response()->json($this->diagnosisPayload($result));
        } catch (\App\Core\Exceptions\MotherCalfSeparationException $e) {
            // Rendered with its code and field, so the screen asks for the kind of weaning.
            throw $e;
        } catch (\App\Core\Exceptions\DomainException $e) {
            return response()->json([
                'message' => $e->getMessage(),
                // A stable reason ("BATCH_DOES_NOT_TAKE_CATEGORY") for the exceptions that carry one.
                ...(method_exists($e, 'getErrorCode') ? ['code' => $e->getErrorCode()] : []),
            ], 422);
        }
    }

    /**
     * Registers bulk gestation diagnosis for multiple caravans.
     */
    public function bulkGestationDiagnosis(
        \App\Http\Requests\Caravans\BulkGestationDiagnosisRequest $request
    ): JsonResponse {
        $validated = $request->validated();
        $companyId = (int) $request->header('X-Company-ID');

        $userId = $request->user()?->id;
        $dtos = array_map(function ($data) use ($userId) {
            return \App\Application\DTOs\RegisterGestationDiagnosisDTO::fromArray($data + ['user_id' => $userId]);
        }, $validated['diagnoses']);

        try {
            $results = ($this->bulkRegisterGestationDiagnosis)($dtos, $companyId);
            return response()->json(
                array_map(fn (\App\Application\DTOs\GestationDiagnosisResult $result): array => $this->diagnosisPayload($result), $results),
                201
            );
        } catch (\App\Core\Exceptions\MotherCalfSeparationException $e) {
            // Rendered with its code and field, so the screen asks for the kind of weaning.
            throw $e;
        } catch (\App\Core\Exceptions\DomainException $e) {
            return response()->json([
                'message' => $e->getMessage(),
                // A stable reason ("BATCH_DOES_NOT_TAKE_CATEGORY") for the exceptions that carry one.
                ...(method_exists($e, 'getErrorCode') ? ['code' => $e->getErrorCode()] : []),
            ], 422);
        }
    }

    /**
     * The caravan after its tacto, plus the warning when the months fall outside its service.
     *
     * @return array<string, mixed>
     */
    private function diagnosisPayload(\App\Application\DTOs\GestationDiagnosisResult $result): array
    {
        return (new CaravanResource($result->caravan))->resolve() + ['conception_warning' => $result->conceptionWarning()];
    }

    /**
     * Lista las caravanas gestantes pertenecientes a un lote.
     */
    public function gestatingByBatch(int $id): JsonResponse
    {
        $entities = ($this->caravan->listGestatingByBatch)($id);
        
        return response()->json(
            CaravanResource::collection($entities)
        );
    }

    /**
     * Transfiere múltiples caravanas a un lote de destino o al Lote Reserva del Sistema.
     */
    public function bulkTransfer(BulkTransferCaravansRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $dto = BulkTransferCaravansDTO::fromArray($validated);

        try {
            $result = ($this->bulkTransferCaravans)($dto);
            return response()->json($result, 200);
        } catch (\App\Core\Exceptions\MotherCalfSeparationException $e) {
            // Rendered with its code and field, so the screen asks for the kind of weaning.
            throw $e;
        } catch (\App\Core\Exceptions\DomainException $e) {
            return response()->json([
                'message' => $e->getMessage(),
                // A stable reason ("BATCH_DOES_NOT_TAKE_CATEGORY") for the exceptions that carry one.
                ...(method_exists($e, 'getErrorCode') ? ['code' => $e->getErrorCode()] : []),
            ], 422);
        }
    }

    /**
     * The owner marks or unmarks animals as fit for breeding (one or many).
     */
    public function bulkBreedingEligibility(UpdateBreedingEligibilityRequest $request): JsonResponse
    {
        $dto = UpdateBreedingEligibilityDTO::fromArray(
            $request->validated(),
            (int) $request->header('X-Company-ID'),
            $request->user()?->id !== null ? (int) $request->user()->id : null
        );

        try {
            return response()->json(($this->caravan->updateBreedingEligibility)($dto), 200);
        } catch (\App\Core\Exceptions\MotherCalfSeparationException $e) {
            // Rendered with its code and field, so the screen asks for the kind of weaning.
            throw $e;
        } catch (\App\Core\Exceptions\DomainException $e) {
            return response()->json([
                'message' => $e->getMessage(),
                // A stable reason ("BATCH_DOES_NOT_TAKE_CATEGORY") for the exceptions that carry one.
                ...(method_exists($e, 'getErrorCode') ? ['code' => $e->getErrorCode()] : []),
            ], 422);
        }
    }
}

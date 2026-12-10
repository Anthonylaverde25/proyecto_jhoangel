<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Application\Services\AiClientWriteJournal;
use App\Application\Services\AiWriteSubjects;
use App\Application\UseCases\ServiceIncidents\ListServiceIncidentsUseCase;
use App\Application\UseCases\ServiceIncidents\RegisterServiceFromIncidentByAiUseCase;
use App\Application\UseCases\ServiceIncidents\RegisterServiceFromIncidentUseCase;
use App\Application\UseCases\ServiceIncidents\ResolveServiceIncidentUseCase;
use App\Application\UseCases\ServiceIncidents\SetAsideIncidentFemalesUseCase;
use App\Application\UseCases\ServiceOrders\GetServiceOrderPlaceUseCase;
use App\Core\Enums\AiWriteAction;
use App\Http\Controllers\Api\Concerns\ResolvesActiveCompany;
use App\Http\Controllers\Controller;
use App\Http\Resources\ServiceOrderResource;
use App\Http\Support\AiClientOriginResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The actions of the service incidents added by Potreros (2.6): crossings raised without an order
 * (P13/P16), «Registrar como servicio» (also for a conception outside its service) and
 * «Apartarlas» for females that should not be with the bulls (P12).
 */
final class ServiceIncidentController extends Controller
{
    use ResolvesActiveCompany;

    public function __construct(
        private readonly ListServiceIncidentsUseCase $list,
        private readonly ResolveServiceIncidentUseCase $resolve,
        private readonly RegisterServiceFromIncidentUseCase $registerService,
        private readonly SetAsideIncidentFemalesUseCase $setAside,
        private readonly GetServiceOrderPlaceUseCase $place,
        private readonly RegisterServiceFromIncidentByAiUseCase $registerServiceByAi,
        private readonly AiClientWriteJournal $journal,
        private readonly AiClientOriginResolver $origins,
    ) {
    }

    /** The place timeline (P18) and the incidents of an order, for its detail (2.7b). */
    public function place(int $id): JsonResponse
    {
        return response()->json(($this->place)($id, $this->activeCompanyId()));
    }

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'paddock_id' => 'nullable|integer',
            'open_only' => 'sometimes|boolean',
        ]);

        return response()->json(['data' => ($this->list)(
            $this->activeCompanyId(),
            isset($validated['paddock_id']) ? (int) $validated['paddock_id'] : null,
            (bool) ($validated['open_only'] ?? true)
        )]);
    }

    public function resolve(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate(['resolution' => 'required|string|max:500']);
        ($this->resolve)($id, $this->activeCompanyId(), $validated['resolution'], $request->user()?->id);

        return response()->json(['message' => 'Novedad resuelta.']);
    }

    public function registerService(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'start_date' => 'required|date',
            'end_date' => 'required|date|after_or_equal:start_date',
            'batch_ids' => 'nullable|array|min:1',
            'batch_ids.*' => 'integer',
            'male_caravan_ids' => 'nullable|array|min:1',
            'male_caravan_ids.*' => 'integer',
        ]);

        $orders = ($this->registerService)(
            $id,
            $this->activeCompanyId(),
            (int) $request->user()->id,
            substr((string) $validated['start_date'], 0, 10),
            substr((string) $validated['end_date'], 0, 10),
            isset($validated['batch_ids']) ? array_map('intval', $validated['batch_ids']) : null,
            isset($validated['male_caravan_ids']) ? array_map('intval', $validated['male_caravan_ids']) : null
        );

        return response()->json(['data' => ServiceOrderResource::collection($orders)], 201);
    }

    /**
     * «Registrar como servicio» of a crossing from an AI channel: dry_run shows what would be created
     * (the review step); recording goes to the AI write journal.
     */
    public function aiRegisterService(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'start_date' => 'nullable|date_format:Y-m-d',
            'end_date' => 'required|date_format:Y-m-d|before_or_equal:today',
            'batch_ids' => 'nullable|array|min:1',
            'batch_ids.*' => 'integer',
            'dry_run' => 'sometimes|boolean',
        ], [
            'end_date.required' => 'Indicá el día en que se separaron los toros de los vientres.',
            'end_date.before_or_equal' => 'El día en que se separaron no puede ser futuro.',
        ]);

        $dryRun = $request->boolean('dry_run');
        $batchIds = isset($validated['batch_ids']) ? array_map('intval', $validated['batch_ids']) : null;
        $run = fn (bool $rehearse): array => ($this->registerServiceByAi)(
            $id,
            $this->activeCompanyId(),
            (int) $request->user()->id,
            $validated['start_date'] ?? null,
            (string) $validated['end_date'],
            $batchIds,
            $rehearse
        );

        $answer = $dryRun
            ? $run(true)
            : $this->journal->within(
                $this->origins->resolve($request),
                AiWriteAction::UNPLANNED_SERVICE_REGISTER,
                fn (): array => $run(false),
                AiWriteSubjects::unplannedService(...),
            );

        return response()->json(['data' => $answer], $dryRun ? 200 : 201);
    }

    public function setAside(Request $request, int $id, int $incidentId): JsonResponse
    {
        $validated = $request->validate([
            'destination_batch_id' => 'required|integer|min:1',
            'date' => 'nullable|date|before_or_equal:today',
        ]);

        $tags = ($this->setAside)(
            $id,
            $incidentId,
            $this->activeCompanyId(),
            $request->user()?->id,
            (int) $validated['destination_batch_id'],
            substr((string) ($validated['date'] ?? now()->toDateString()), 0, 10)
        );

        return response()->json(['message' => 'Novedad resuelta.', 'set_aside' => $tags]);
    }
}

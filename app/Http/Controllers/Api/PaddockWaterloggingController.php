<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Application\UseCases\Paddocks\DeletePaddockWaterloggingUseCase;
use App\Application\UseCases\Paddocks\GetPaddockWaterloggingsUseCase;
use App\Application\UseCases\Paddocks\SavePaddockWaterloggingUseCase;
use App\Core\Entities\PaddockWaterloggingEntity;
use App\Http\Controllers\Api\Concerns\ResolvesActiveCompany;
use App\Http\Controllers\Controller;
use App\Http\Requests\Paddocks\SavePaddockWaterloggingRequest;
use App\Http\Resources\PaddockWaterloggingResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** The times a paddock was under water. The current one is also read with its occupancy. */
class PaddockWaterloggingController extends Controller
{
    use ResolvesActiveCompany;

    public function index(Request $request, GetPaddockWaterloggingsUseCase $waterloggings, int $id): JsonResponse
    {
        return response()->json(array_map(
            static fn (PaddockWaterloggingEntity $w): array => (new PaddockWaterloggingResource($w))->toArray($request),
            $waterloggings($id, $this->activeCompanyId()),
        ));
    }

    public function store(SavePaddockWaterloggingRequest $request, SavePaddockWaterloggingUseCase $save, int $id): JsonResponse
    {
        return $this->saved($request, $save, $id, null, 201);
    }

    public function update(SavePaddockWaterloggingRequest $request, SavePaddockWaterloggingUseCase $save, int $id, int $waterloggingId): JsonResponse
    {
        return $this->saved($request, $save, $id, $waterloggingId, 200);
    }

    public function destroy(DeletePaddockWaterloggingUseCase $delete, int $id, int $waterloggingId): Response
    {
        $delete($id, $waterloggingId, $this->activeCompanyId());

        return response()->noContent();
    }

    private function saved(SavePaddockWaterloggingRequest $request, SavePaddockWaterloggingUseCase $save, int $id, ?int $waterloggingId, int $status): JsonResponse
    {
        $waterlogging = $save(
            $id,
            $waterloggingId,
            $this->activeCompanyId(),
            $request->extent(),
            (string) $request->validated('started_on'),
            $request->validated('ended_on'),
            $request->validated('area_ha'),
            $request->validated('notes'),
            $request->user()?->id !== null ? (int) $request->user()->id : null,
        );

        return response()->json((new PaddockWaterloggingResource($waterlogging))->toArray($request), $status);
    }
}

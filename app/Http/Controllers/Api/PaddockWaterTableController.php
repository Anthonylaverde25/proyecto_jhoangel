<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Application\UseCases\Paddocks\DeletePaddockWaterTableReadingUseCase;
use App\Application\UseCases\Paddocks\GetPaddockWaterTableReadingsUseCase;
use App\Application\UseCases\Paddocks\SavePaddockWaterTableReadingUseCase;
use App\Http\Controllers\Api\Concerns\ResolvesActiveCompany;
use App\Http\Controllers\Controller;
use App\Http\Requests\Paddocks\SavePaddockWaterTableReadingRequest;
use App\Http\Resources\PaddockWaterTableReadingResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

/** The readings of the water table of a paddock. The last one is also read with its occupancy. */
class PaddockWaterTableController extends Controller
{
    use ResolvesActiveCompany;

    public function __construct(
        private readonly GetPaddockWaterTableReadingsUseCase $readings,
        private readonly SavePaddockWaterTableReadingUseCase $save,
    ) {
    }

    public function index(int $id): JsonResponse
    {
        return response()->json(PaddockWaterTableReadingResource::rows(($this->readings)($id, $this->activeCompanyId())));
    }

    public function store(SavePaddockWaterTableReadingRequest $request, int $id): JsonResponse
    {
        return $this->saved($request, $id, null, 201);
    }

    public function update(SavePaddockWaterTableReadingRequest $request, int $id, int $readingId): JsonResponse
    {
        return $this->saved($request, $id, $readingId, 200);
    }

    public function destroy(DeletePaddockWaterTableReadingUseCase $delete, int $id, int $readingId): Response
    {
        $delete($id, $readingId, $this->activeCompanyId());

        return response()->noContent();
    }

    private function saved(SavePaddockWaterTableReadingRequest $request, int $id, ?int $readingId, int $status): JsonResponse
    {
        $companyId = $this->activeCompanyId();
        $saved = ($this->save)(
            $id,
            $readingId,
            $companyId,
            (string) $request->validated('measured_on'),
            (string) $request->validated('depth_m'),
            $request->validated('notes'),
            $request->user()?->id !== null ? (int) $request->user()->id : null,
        );
        // Told as in the history, with what it changed since the reading before.
        $rows = PaddockWaterTableReadingResource::rows(($this->readings)($id, $companyId));

        return response()->json($rows[array_search($saved->id, array_column($rows, 'id'), true)], $status);
    }
}

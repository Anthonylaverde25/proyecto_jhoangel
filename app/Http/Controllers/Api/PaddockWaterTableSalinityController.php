<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Application\UseCases\Paddocks\DeletePaddockWaterTableSalinityUseCase;
use App\Application\UseCases\Paddocks\GetPaddockWaterTableSalinitiesUseCase;
use App\Application\UseCases\Paddocks\SavePaddockWaterTableSalinityUseCase;
use App\Http\Controllers\Api\Concerns\ResolvesActiveCompany;
use App\Http\Controllers\Controller;
use App\Http\Requests\Paddocks\SavePaddockWaterTableSalinityRequest;
use App\Http\Resources\PaddockWaterTableSalinityResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

/** The salinity samples of the water table of a paddock. The last one is also read with its occupancy. */
class PaddockWaterTableSalinityController extends Controller
{
    use ResolvesActiveCompany;

    public function __construct(private readonly SavePaddockWaterTableSalinityUseCase $save)
    {
    }

    public function index(GetPaddockWaterTableSalinitiesUseCase $samples, int $id): JsonResponse
    {
        return response()->json([
            'reference' => PaddockWaterTableSalinityResource::reference(),
            'samples' => array_map(PaddockWaterTableSalinityResource::row(...), $samples($id, $this->activeCompanyId())),
        ]);
    }

    public function store(SavePaddockWaterTableSalinityRequest $request, int $id): JsonResponse
    {
        return $this->saved($request, $id, null, 201);
    }

    public function update(SavePaddockWaterTableSalinityRequest $request, int $id, int $sampleId): JsonResponse
    {
        return $this->saved($request, $id, $sampleId, 200);
    }

    public function destroy(DeletePaddockWaterTableSalinityUseCase $delete, int $id, int $sampleId): Response
    {
        $delete($id, $sampleId, $this->activeCompanyId());

        return response()->noContent();
    }

    private function saved(SavePaddockWaterTableSalinityRequest $request, int $id, ?int $sampleId, int $status): JsonResponse
    {
        $saved = ($this->save)(
            $id,
            $sampleId,
            $this->activeCompanyId(),
            (string) $request->validated('sampled_on'),
            (string) $request->validated('salinity_ds_m'),
            $request->validated('notes'),
            $request->user()?->id !== null ? (int) $request->user()->id : null,
        );

        return response()->json(PaddockWaterTableSalinityResource::row($saved), $status);
    }
}

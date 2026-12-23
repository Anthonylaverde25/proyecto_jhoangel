<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Application\UseCases\Paddocks\SavePaddockEnvironmentsUseCase;
use App\Http\Controllers\Api\Concerns\ResolvesActiveCompany;
use App\Http\Controllers\Controller;
use App\Http\Requests\Paddocks\SavePaddockEnvironmentsRequest;
use App\Http\Resources\PaddockEnvironmentResource;
use Illuminate\Http\JsonResponse;

/** The kinds of land of a paddock. They are read with its occupancy. */
class PaddockEnvironmentController extends Controller
{
    use ResolvesActiveCompany;

    public function update(SavePaddockEnvironmentsRequest $request, SavePaddockEnvironmentsUseCase $save, int $id): JsonResponse
    {
        $environments = $save(
            $id,
            $this->activeCompanyId(),
            $request->environments(),
            $request->user()?->id !== null ? (int) $request->user()->id : null,
        );

        return response()->json(PaddockEnvironmentResource::rows($environments, $request));
    }
}

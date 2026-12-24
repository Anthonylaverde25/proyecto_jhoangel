<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Application\UseCases\Paddocks\CorrectPaddockCoverForagesUseCase;
use App\Application\UseCases\Paddocks\DeletePaddockCoverUseCase;
use App\Application\UseCases\Paddocks\GetPaddockCoversUseCase;
use App\Application\UseCases\Paddocks\RegisterPaddockCoverUseCase;
use App\Core\Entities\PaddockCoverEntity;
use App\Http\Controllers\Api\Concerns\ResolvesActiveCompany;
use App\Http\Controllers\Controller;
use App\Http\Requests\Paddocks\CorrectPaddockCoverForagesRequest;
use App\Http\Requests\Paddocks\RegisterPaddockCoverRequest;
use App\Http\Resources\PaddockCoverResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** What each paddock is used for, its forages, and its history. */
class PaddockCoverController extends Controller
{
    use ResolvesActiveCompany;

    public function index(Request $request, GetPaddockCoversUseCase $covers, int $id): JsonResponse
    {
        return response()->json(array_map(
            fn (PaddockCoverEntity $c) => (new PaddockCoverResource($c))->toArray($request),
            $covers($id, $this->activeCompanyId()),
        ));
    }

    public function store(RegisterPaddockCoverRequest $request, RegisterPaddockCoverUseCase $register, int $id): JsonResponse
    {
        $cover = $register(
            $id,
            $this->activeCompanyId(),
            $request->landUse(),
            $request->validated('started_on'),
            $request->validated('ended_on'),
            $request->validated('notes'),
            $request->forages(),
            $request->user()?->id !== null ? (int) $request->user()->id : null,
        );

        return response()->json((new PaddockCoverResource($cover))->toArray($request), 201);
    }

    public function correctForages(CorrectPaddockCoverForagesRequest $request, CorrectPaddockCoverForagesUseCase $correct, int $id, int $coverId): JsonResponse
    {
        $cover = $correct($id, $coverId, $this->activeCompanyId(), $request->forages());

        return response()->json((new PaddockCoverResource($cover))->toArray($request));
    }

    public function destroy(DeletePaddockCoverUseCase $delete, int $id, int $coverId): Response
    {
        $delete($id, $coverId, $this->activeCompanyId());

        return response()->noContent();
    }
}

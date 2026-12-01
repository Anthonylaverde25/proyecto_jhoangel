<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Application\UseCases\BirthOrders\GetCalvingProgressUseCase;
use App\Core\Interfaces\ICompanyContext;
use App\Http\Controllers\Controller;
use App\Http\Requests\BirthOrders\CalvingProgressRequest;
use Illuminate\Http\JsonResponse;

/** GET /calving-progress: how the calving goes, by batch, with one flat row per female and calving. */
class CalvingProgressController extends Controller
{
    public function __construct(
        private readonly GetCalvingProgressUseCase $progress,
        private readonly ICompanyContext $companyContext,
    ) {
    }

    public function __invoke(CalvingProgressRequest $request): JsonResponse
    {
        return response()->json(['data' => ($this->progress)(
            (int) $this->companyContext->getCompanyId(),
            $request->batchId(),
            $request->from(),
            $request->to(),
        )]);
    }
}

<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Application\UseCases\Batches\ListAnimalsOutOfBatchTypeUseCase;
use App\Core\Interfaces\ICompanyContext;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** GET /batches/out-of-type: the animals whose batch type no longer receives them (a pending). */
final class AnimalsOutOfBatchTypeController extends Controller
{
    public function __construct(
        private readonly ICompanyContext $companyContext,
        private readonly ListAnimalsOutOfBatchTypeUseCase $listOutOfType
    ) {
    }

    public function __invoke(Request $request): JsonResponse
    {
        $batchId = $request->query('batch_id');

        return response()->json(['data' => ($this->listOutOfType)(
            (int) $this->companyContext->getCompanyId(),
            is_numeric($batchId) ? (int) $batchId : null
        )]);
    }
}

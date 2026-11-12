<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Application\UseCases\Replacement\ListReplacementHeifersUseCase;
use App\Http\Controllers\Api\Concerns\ResolvesActiveCompany;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * GET /replacement/heifers: the replacement heifers of the own herd, one flat row each, for the
 * assistant and the MCP. Read-only; an optional batch_id narrows it to one batch.
 */
final class ListReplacementHeifersController extends Controller
{
    use ResolvesActiveCompany;

    public function __construct(private readonly ListReplacementHeifersUseCase $listHeifers)
    {
    }

    public function __invoke(Request $request): JsonResponse
    {
        $batchId = is_numeric($request->query('batch_id')) ? (int) $request->query('batch_id') : null;

        return response()->json(($this->listHeifers)($this->activeCompanyId(), $batchId));
    }
}

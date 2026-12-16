<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Application\UseCases\MaleExposure\ListMalesAtRiskUseCase;
use App\Http\Controllers\Api\Concerns\ResolvesActiveCompany;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** GET /batches/males-at-risk: males not castrated living with females they could get pregnant. */
final class MalesAtRiskController extends Controller
{
    use ResolvesActiveCompany;

    public function __invoke(Request $request, ListMalesAtRiskUseCase $malesAtRisk): JsonResponse
    {
        $validated = $request->validate(['batch_id' => 'nullable|integer', 'paddock_id' => 'nullable|integer']);

        return response()->json(['data' => $malesAtRisk(
            $this->activeCompanyId(),
            now()->toDateString(),
            isset($validated['batch_id']) ? (int) $validated['batch_id'] : null,
            isset($validated['paddock_id']) ? (int) $validated['paddock_id'] : null,
        )]);
    }
}

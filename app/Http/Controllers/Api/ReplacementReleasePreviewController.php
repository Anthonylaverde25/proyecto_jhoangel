<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Application\UseCases\Caravans\PreviewReplacementReleaseUseCase;
use App\Http\Controllers\Controller;
use App\Http\Requests\Caravans\PreviewReplacementReleaseRequest;
use Illuminate\Http\JsonResponse;

/**
 * POST /caravans/replacement-release/preview: the replacement heifers of a planned movement that
 * will lose the replacement subcategory because they go to Invernada.
 */
final class ReplacementReleasePreviewController extends Controller
{
    public function __invoke(PreviewReplacementReleaseRequest $request, PreviewReplacementReleaseUseCase $useCase): JsonResponse
    {
        return response()->json(['data' => $useCase($request->moves())]);
    }
}

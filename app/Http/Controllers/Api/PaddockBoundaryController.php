<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Application\UseCases\Paddocks\PaddockBoundaryUseCases;
use App\Core\ValueObjects\BoundaryWarning;
use App\Http\Controllers\Api\Concerns\ResolvesActiveCompany;
use App\Http\Controllers\Controller;
use App\Http\Requests\Paddocks\DrawPaddockBoundaryRequest;
use App\Http\Resources\PaddockBoundaryMapResource;
use App\Http\Resources\PaddockBoundaryResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Drawn outlines of paddocks on the satellite map: read with the herd (herd.batches.view), drawn and
 * removed with the paddock catalog (settings.livestock.write, MP2).
 */
class PaddockBoundaryController extends Controller
{
    use ResolvesActiveCompany;

    public function __construct(private readonly PaddockBoundaryUseCases $boundaries)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $map = ($this->boundaries->list)($this->activeCompanyId());

        return response()->json((new PaddockBoundaryMapResource($map))->toArray($request));
    }

    public function update(DrawPaddockBoundaryRequest $request, int $id): JsonResponse
    {
        $userId = $request->user()?->id !== null ? (int) $request->user()->id : null;
        $drawing = ($this->boundaries->draw)($id, $this->activeCompanyId(), $request->geometry(), $userId);

        return response()->json([
            'feature' => (new PaddockBoundaryResource($drawing->view))->toArray($request),
            'warnings' => array_map(
                static fn (BoundaryWarning $w) => ['code' => $w->code->value, 'message' => $w->message],
                $drawing->warnings,
            ),
        ]);
    }

    public function destroy(int $id): Response
    {
        ($this->boundaries->remove)($id, $this->activeCompanyId());

        return response()->noContent();
    }
}

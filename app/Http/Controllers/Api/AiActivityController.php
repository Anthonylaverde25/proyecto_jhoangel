<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Application\UseCases\AiActivity\ListAiClientWritesUseCase;
use App\Core\Interfaces\ICompanyContext;
use App\Http\Controllers\Controller;
use App\Http\Requests\AiActivity\ListAiClientWritesRequest;
use App\Http\Resources\AiClientWriteResource;
use Illuminate\Http\JsonResponse;

/** Configuración → Registros de IA: every record an AI channel created or changed in the company. */
final class AiActivityController extends Controller
{
    public function index(ListAiClientWritesRequest $request, ListAiClientWritesUseCase $useCase, ICompanyContext $companyContext): JsonResponse
    {
        $page = $useCase($request->toFilter((int) $companyContext->getCompanyId()));

        return response()->json([
            'data' => AiClientWriteResource::collection($page['items'])->resolve($request),
            'meta' => [
                'total' => $page['total'],
                'page' => $page['page'],
                'per_page' => $page['per_page'],
                'last_page' => max(1, (int) ceil($page['total'] / $page['per_page'])),
                'channel_counts' => $page['channel_counts'],
            ],
        ]);
    }
}

<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Application\DTOs\RegisterDehorningDTO;
use App\Application\UseCases\Dehornings\ListDehorningCandidatesUseCase;
use App\Application\UseCases\Dehornings\RegisterDehorningUseCase;
use App\Application\UseCases\Dehornings\VoidDehorningUseCase;
use App\Core\Enums\DehorningMethod;
use App\Core\Interfaces\ICompanyContext;
use App\Http\Controllers\Controller;
use App\Http\Requests\RegisterDehorningRequest;
use App\Http\Requests\VoidDehorningRequest;
use App\Http\Resources\DehorningCandidateResource;
use App\Http\Resources\DehorningResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class DehorningController extends Controller
{
    public function __construct(
        private readonly ICompanyContext $companyContext
    ) {
    }

    public function candidates(Request $request, int $batchId, ListDehorningCandidatesUseCase $useCase): JsonResponse
    {
        $companyId = (int) $this->companyContext->getCompanyId();
        $result = $useCase($companyId, $batchId);

        return response()->json([
            'data' => DehorningCandidateResource::collection($result['candidates']),
        ]);
    }

    public function store(RegisterDehorningRequest $request, RegisterDehorningUseCase $useCase): JsonResponse
    {
        $companyId = (int) $this->companyContext->getCompanyId();
        $userId = $request->user()?->id ? (int) $request->user()->id : null;

        $methodRaw = $request->validated('method');
        $method = $methodRaw !== null ? DehorningMethod::tryFrom($methodRaw) : null;

        $dto = new RegisterDehorningDTO(
            companyId: $companyId,
            userId: $userId,
            dehornedOn: (string) $request->validated('dehorned_on'),
            method: $method,
            notes: $request->validated('notes'),
            items: $request->validated('items')
        );

        $results = $useCase($dto);

        return response()->json(DehorningResource::collection($results), 201);
    }

    public function void(VoidDehorningRequest $request, int $id, VoidDehorningUseCase $useCase): JsonResponse
    {
        $companyId = (int) $this->companyContext->getCompanyId();
        $userId = $request->user()?->id ? (int) $request->user()->id : null;

        $result = $useCase(
            companyId: $companyId,
            dehorningId: $id,
            reason: $request->validated('reason'),
            userId: $userId
        );

        return response()->json(new DehorningResource($result), 200);
    }
}

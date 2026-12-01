<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Application\Aggregators\GeneticsUseCases;
use App\Core\Interfaces\ICompanyContext;
use App\Http\Controllers\Controller;
use App\Http\Requests\Genetics\GetDescendantsRequest;
use App\Http\Requests\Genetics\GetKinshipRequest;
use App\Http\Requests\Genetics\GetPedigreeRequest;
use App\Http\Requests\Genetics\ListInbreedingRequest;
use App\Http\Requests\Genetics\MatingSimulationRequest;
use Illuminate\Http\JsonResponse;

/**
 * Thin REST controller for pedigree, descendants, kinship, herd inbreeding, and mating simulation.
 */
final class GeneticsController extends Controller
{
    public function __construct(
        private readonly GeneticsUseCases $genetics,
        private readonly ICompanyContext $companyContext,
    ) {
    }

    public function pedigree(int $id, GetPedigreeRequest $request): JsonResponse
    {
        $generations = (int) $request->validated('generations', 3);
        $data = ($this->genetics->pedigree)($id, $this->companyId(), $generations);

        if ($data === null) {
            return response()->json(['message' => 'Caravana no encontrada.'], 404);
        }

        return response()->json($data);
    }

    public function descendants(int $id, GetDescendantsRequest $request): JsonResponse
    {
        $generations = (int) $request->validated('generations', 2);
        $data = ($this->genetics->descendants)($id, $this->companyId(), $generations);

        if ($data === null) {
            return response()->json(['message' => 'Caravana no encontrada.'], 404);
        }

        return response()->json($data);
    }

    public function kinship(GetKinshipRequest $request): JsonResponse
    {
        $a = (int) $request->validated('a');
        $b = (int) $request->validated('b');
        $data = ($this->genetics->kinship)($a, $b, $this->companyId());

        if ($data === null) {
            return response()->json(['message' => 'Caravana no encontrada.'], 404);
        }

        return response()->json($data);
    }

    public function inbreeding(ListInbreedingRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $filters = [
            'batch_id' => isset($validated['batch_id']) ? (int) $validated['batch_id'] : null,
            'sex' => $validated['sex'] ?? null,
            'category_id' => isset($validated['category_id']) ? (int) $validated['category_id'] : null,
            'risk' => $validated['risk'] ?? null,
            'search' => $validated['search'] ?? null,
            'in_herd_only' => $request->boolean('in_herd_only', true),
            'page' => (int) ($validated['page'] ?? 1),
            'per_page' => (int) ($validated['per_page'] ?? 50),
        ];

        return response()->json(($this->genetics->inbreeding)($this->companyId(), $filters));
    }

    public function matingSimulation(MatingSimulationRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $bullIds = array_map('intval', $validated['bull_ids']);
        $batchId = isset($validated['batch_id']) ? (int) $validated['batch_id'] : null;
        $femaleIds = isset($validated['female_ids']) ? array_map('intval', $validated['female_ids']) : null;

        return response()->json(
            ($this->genetics->matingSimulation)($this->companyId(), $bullIds, $batchId, $femaleIds)
        );
    }

    private function companyId(): int
    {
        return (int) $this->companyContext->getCompanyId();
    }
}

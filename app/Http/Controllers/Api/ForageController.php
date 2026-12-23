<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Application\UseCases\Forages\ListForagesUseCase;
use App\Application\UseCases\Forages\SaveForageUseCase;
use App\Application\UseCases\Forages\SetForageActiveUseCase;
use App\Core\Entities\ForageEntity;
use App\Http\Controllers\Api\Concerns\ResolvesActiveCompany;
use App\Http\Controllers\Controller;
use App\Http\Requests\Forages\SaveForageRequest;
use App\Http\Requests\Forages\SetForageActiveRequest;
use App\Http\Resources\ForageResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The company's forages (Configuración → Hacienda → Forrajes). */
class ForageController extends Controller
{
    use ResolvesActiveCompany;

    public function index(Request $request, ListForagesUseCase $list): JsonResponse
    {
        $forages = $list($this->activeCompanyId(), $request->boolean('active'));

        return response()->json(array_map(fn (ForageEntity $f) => (new ForageResource($f))->toArray($request), $forages));
    }

    public function store(SaveForageRequest $request, SaveForageUseCase $save): JsonResponse
    {
        return response()->json($this->saved($request, $save, null), 201);
    }

    public function update(SaveForageRequest $request, SaveForageUseCase $save, int $id): JsonResponse
    {
        return response()->json($this->saved($request, $save, $id));
    }

    public function setActive(SetForageActiveRequest $request, SetForageActiveUseCase $setActive, int $id): JsonResponse
    {
        $forage = $setActive($id, $this->activeCompanyId(), $request->boolean('is_active'));

        return response()->json((new ForageResource($forage))->toArray($request));
    }

    /** @return array<string, mixed> */
    private function saved(SaveForageRequest $request, SaveForageUseCase $save, ?int $id): array
    {
        $forage = $save(
            $id,
            $this->activeCompanyId(),
            (string) $request->validated('name'),
            $request->validated('scientific_name'),
            $request->family(),
            $request->lifeCycle(),
        );

        return (new ForageResource($forage))->toArray($request);
    }
}

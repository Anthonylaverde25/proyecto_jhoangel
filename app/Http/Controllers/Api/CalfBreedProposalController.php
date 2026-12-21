<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Application\Services\BreedCompositionPresenter;
use App\Application\Services\CaravanBreedDescriber;
use App\Application\Services\CaravanBreedEditor;
use App\Application\UseCases\BirthOrders\ProposeCalfBreedsUseCase;
use App\Http\Controllers\Api\Concerns\ResolvesActiveCompany;
use App\Http\Controllers\Controller;
use App\Http\Requests\BirthOrders\ProposeCalfBreedsRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

/** The breed of a calf: proposed before its calving, and "volver a la propuesta" afterwards. */
final class CalfBreedProposalController extends Controller
{
    use ResolvesActiveCompany;

    public function propose(ProposeCalfBreedsRequest $request, ProposeCalfBreedsUseCase $propose): JsonResponse
    {
        return response()->json(['data' => $propose($request->rows(), $this->activeCompanyId(), $request->birthDate())]);
    }

    /** Back to the proposal: the breed recalculated from the parents with the current threshold. */
    public function revert(int $id, CaravanBreedEditor $editor, CaravanBreedDescriber $describer): JsonResponse
    {
        DB::transaction(fn () => $editor->revertToProposal($id, $this->activeCompanyId()));

        return response()->json(['data' => $describer->describe([$id])[$id] ?? null]);
    }
}

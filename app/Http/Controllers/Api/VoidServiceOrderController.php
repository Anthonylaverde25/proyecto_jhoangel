<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Application\UseCases\ServiceOrders\VoidServiceOrderUseCase;
use App\Http\Controllers\Api\Concerns\ResolvesActiveCompany;
use App\Http\Controllers\Controller;
use App\Http\Requests\ServiceOrders\VoidServiceOrderRequest;
use App\Http\Resources\ServiceOrderResource;
use Illuminate\Http\JsonResponse;

/** "Anular orden": undoes a started service order loaded by mistake (breeding.services.void). */
final class VoidServiceOrderController extends Controller
{
    use ResolvesActiveCompany;

    public function __construct(private readonly VoidServiceOrderUseCase $voidOrder)
    {
    }

    public function __invoke(VoidServiceOrderRequest $request, int $id): JsonResponse
    {
        $order = ($this->voidOrder)($id, $this->activeCompanyId(), (int) $request->user()->id, (string) $request->validated('reason'));

        return response()->json(new ServiceOrderResource($order));
    }
}

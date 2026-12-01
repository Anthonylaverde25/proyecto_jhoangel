<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Application\UseCases\ServiceOrders\BuildServiceOrderWhatsAppShareUseCase;
use App\Core\Exceptions\ServiceOrderDomainException;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class ServiceOrderWhatsAppShareController extends Controller
{
    public function __invoke(Request $request, int $id, BuildServiceOrderWhatsAppShareUseCase $useCase): JsonResponse
    {
        $validated = $request->validate([
            'employee_id' => ['required', 'integer', 'min:1'],
        ]);

        $companyId = (int) $request->header('X-Company-ID');

        try {
            $payload = $useCase($id, (int) $validated['employee_id'], $companyId);
        } catch (ServiceOrderDomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        if ($payload === null) {
            return response()->json(['message' => 'Orden de servicio no encontrada.'], 404);
        }

        return response()->json($payload);
    }
}

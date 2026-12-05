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
            'employee_id' => ['nullable', 'integer', 'min:1'],
        ]);

        $companyId = (int) $request->header('X-Company-ID');
        $employeeId = isset($validated['employee_id']) ? (int) $validated['employee_id'] : null;

        try {
            $payload = $useCase($id, $employeeId, $companyId);
        } catch (ServiceOrderDomainException $e) {
            return response()->json(array_filter([
                'message' => $e->getMessage(),
                'code' => $e->getReasonCode(),
            ], static fn ($value) => $value !== null), 422);
        }

        if ($payload === null) {
            return response()->json(['message' => 'Orden de servicio no encontrada.'], 404);
        }

        return response()->json($payload);
    }
}

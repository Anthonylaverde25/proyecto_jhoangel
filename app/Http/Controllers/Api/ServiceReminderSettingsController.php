<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Application\UseCases\ServiceReminders\ServiceReminderSettingsUseCase;
use App\Http\Controllers\Api\Concerns\ResolvesActiveCompany;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Configuración → Hacienda: every how many days the responsible person of a natural service is asked
 * by WhatsApp where it is (Potreros 2.9, P27). 0 = off.
 */
final class ServiceReminderSettingsController extends Controller
{
    use ResolvesActiveCompany;

    public function __construct(private readonly ServiceReminderSettingsUseCase $settings)
    {
    }

    public function show(): JsonResponse
    {
        return response()->json(($this->settings)($this->activeCompanyId()));
    }

    public function save(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'days' => 'required|integer|min:0|max:' . ServiceReminderSettingsUseCase::MAX_DAYS,
        ], [
            'days.max' => 'El recordatorio no puede espaciarse más de ' . ServiceReminderSettingsUseCase::MAX_DAYS . ' días.',
            'days.min' => 'Los días no pueden ser negativos; 0 lo apaga.',
        ]);

        return response()->json(($this->settings)($this->activeCompanyId(), (int) $validated['days']));
    }
}

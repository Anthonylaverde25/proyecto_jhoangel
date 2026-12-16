<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Application\UseCases\MaleExposure\MaleServiceAgeSettingsUseCase;
use App\Core\ValueObjects\MaleServiceAge;
use App\Http\Controllers\Api\Concerns\ResolvesActiveCompany;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Configuración → Hacienda: from what age an entire male can serve and how long before to warn. */
final class MaleServiceAgeSettingsController extends Controller
{
    use ResolvesActiveCompany;

    public function __construct(private readonly MaleServiceAgeSettingsUseCase $settings)
    {
    }

    public function show(): JsonResponse
    {
        return response()->json(($this->settings)($this->activeCompanyId()));
    }

    public function save(Request $request): JsonResponse
    {
        $ages = 'La edad va de ' . MaleServiceAge::MIN_MONTHS . ' a ' . MaleServiceAge::MAX_MONTHS . ' meses.';
        $warning = 'La anticipación va de 0 a ' . MaleServiceAge::MAX_WARNING_MONTHS . ' meses.';
        $validated = $request->validate([
            'service_age_months' => 'required|integer|between:' . MaleServiceAge::MIN_MONTHS . ',' . MaleServiceAge::MAX_MONTHS,
            'warning_months' => 'required|integer|between:0,' . MaleServiceAge::MAX_WARNING_MONTHS,
        ], [
            'service_age_months.*' => $ages,
            'warning_months.*' => $warning,
        ]);

        return response()->json(($this->settings)(
            $this->activeCompanyId(),
            new MaleServiceAge((int) $validated['service_age_months'], (int) $validated['warning_months'])
        ));
    }
}

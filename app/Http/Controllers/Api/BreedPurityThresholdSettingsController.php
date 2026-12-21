<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Application\UseCases\Breeds\BreedPurityThresholdSettingsUseCase;
use App\Core\ValueObjects\BreedPurityThreshold;
use App\Http\Controllers\Api\Concerns\ResolvesActiveCompany;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Configuración → Hacienda → Razas: from what share of one breed a calf is that breed (D13). */
final class BreedPurityThresholdSettingsController extends Controller
{
    use ResolvesActiveCompany;

    public function __construct(private readonly BreedPurityThresholdSettingsUseCase $settings)
    {
    }

    public function show(): JsonResponse
    {
        return response()->json(($this->settings)($this->activeCompanyId()));
    }

    public function save(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'share' => 'required|integer|in:' . implode(',', BreedPurityThreshold::ALLOWED),
        ], [
            'share.*' => 'Elegí una de las opciones: 100 %, 96,88 %, 93,75 % u 87,5 %.',
        ]);

        return response()->json(($this->settings)(
            $this->activeCompanyId(),
            new BreedPurityThreshold((int) $validated['share'])
        ));
    }
}

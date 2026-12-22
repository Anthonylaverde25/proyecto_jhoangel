<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Application\UseCases\Activities\ListActivityMovementsUseCase;
use App\Core\Enums\AnimalSex;
use App\Core\ValueObjects\ActivityMovementCriteria;
use App\Http\Controllers\Api\Concerns\ResolvesActiveCompany;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * GET /activities/movements: the animals moved between batches (transfers and weanings) or whose
 * whole batch became Cría (stage change), one flat row each, for the assistant and the MCP. Read-only; unknown or malformed filters are ignored.
 */
final class ListActivityMovementsController extends Controller
{
    use ResolvesActiveCompany;

    public function __construct(private readonly ListActivityMovementsUseCase $listMovements)
    {
    }

    public function __invoke(Request $request): JsonResponse
    {
        $number = fn (string $key) => is_numeric($request->query($key)) ? (int) $request->query($key) : null;
        $date = fn (string $key) => is_string($request->query($key)) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $request->query($key)) === 1 ? $request->query($key) : null;
        $text = fn (string $key) => is_string($request->query($key)) && trim($request->query($key)) !== '' ? trim($request->query($key)) : null;

        $sex = $text('sex');
        $kind = $text('kind') !== null ? strtoupper($text('kind')) : null;
        $changesActivity = $request->query('changes_activity');

        return response()->json(($this->listMovements)(new ActivityMovementCriteria(
            companyId: $this->activeCompanyId(),
            from: $date('from'),
            to: $date('to'),
            fromActivityId: $number('from_activity_id'),
            toActivityId: $number('to_activity_id'),
            batchId: $number('batch_id'),
            categoryId: $number('category_id'),
            sex: $sex !== null && AnimalSex::tryFrom(strtoupper($sex)) !== null ? strtoupper($sex) : null,
            orderCode: $text('order_code') !== null ? strtoupper($text('order_code')) : null,
            kind: in_array($kind, [ActivityMovementCriteria::KIND_TRANSFER, ActivityMovementCriteria::KIND_WEANING, ActivityMovementCriteria::KIND_STAGE_CHANGE], true) ? $kind : null,
            caravanId: $number('caravan_id'),
            changesActivity: is_string($changesActivity) && in_array($changesActivity, ['1', 'true', '0', 'false'], true)
                ? in_array($changesActivity, ['1', 'true'], true)
                : null,
        )));
    }
}

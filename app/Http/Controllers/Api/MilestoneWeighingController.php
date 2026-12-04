<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Application\UseCases\MilestoneWeighings\MilestoneWeighingUseCases;
use App\Core\Enums\WeighingMilestone;
use App\Core\Exceptions\MilestoneWeighingException;
use App\Core\Interfaces\ICompanyContext;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Birth and weaning weights: the calves still to weigh, loading their weight later, the company's
 * scales and the problems raised about them.
 */
class MilestoneWeighingController extends Controller
{
    public function __construct(
        private readonly MilestoneWeighingUseCases $useCases,
        private readonly ICompanyContext $companyContext
    ) {
    }

    /** "Pesadas pendientes", optionally of one milestone or one order. */
    public function pending(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'milestone' => ['nullable', Rule::enum(WeighingMilestone::class)],
            'weaning_order_id' => 'nullable|integer',
            'birth_order_id' => 'nullable|integer',
        ]);

        return response()->json(($this->useCases->pending)(
            $this->companyId(),
            isset($validated['milestone']) ? WeighingMilestone::from($validated['milestone']) : null,
            isset($validated['weaning_order_id']) ? (int) $validated['weaning_order_id'] : null,
            isset($validated['birth_order_id']) ? (int) $validated['birth_order_id'] : null,
        ));
    }

    /** What a weighing of the animal on that day (today by default) would count as. */
    public function forCaravan(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate(['date' => 'nullable|date']);

        return response()->json(['data' => ($this->useCases->caravan)(
            $this->companyId(),
            $id,
            (string) ($validated['date'] ?? now()->toDateString())
        )]);
    }

    /** "Cargar pesos": weights taken later, within the scale. */
    public function record(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'weighing_date' => 'required|date',
            'weights' => 'required|array|min:1',
            'weights.*.caravan_id' => 'required|integer|distinct',
            'weights.*.weight' => 'required|numeric|gt:0|max:2000',
        ], [
            'weights.*.weight.required' => 'Falta el peso de un ternero.',
            'weights.*.weight.gt' => 'El peso tiene que ser mayor a cero.',
            'weights.*.weight.max' => 'El peso no puede superar los 2000 kg.',
        ]);

        $weights = [];
        foreach ($validated['weights'] as $row) {
            $weights[(int) $row['caravan_id']] = (float) $row['weight'];
        }

        return $this->guard(fn () => response()->json(($this->useCases->record)(
            $this->companyId(),
            (string) $validated['weighing_date'],
            $weights
        )));
    }

    public function windows(): JsonResponse
    {
        return response()->json(['windows' => $this->useCases->windows->get($this->companyId())]);
    }

    public function saveWindows(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'windows' => 'required|array|min:1',
            'windows.*.milestone' => ['required', Rule::enum(WeighingMilestone::class), 'distinct'],
            'windows.*.on_time_days' => 'required|integer|min:0|max:365',
            'windows.*.late_days' => 'required|integer|min:1|max:365',
            'windows.*.critical_days' => 'required|integer|min:1|max:365',
            'windows.*.last_warning_days' => 'required|integer|min:1|max:365',
        ]);

        return $this->guard(fn () => response()->json([
            'windows' => $this->useCases->windows->save($this->companyId(), $validated['windows']),
        ]));
    }

    public function incidents(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'status' => 'nullable|in:OPEN,RESOLVED',
            'weaning_order_id' => 'nullable|integer',
            'birth_order_id' => 'nullable|integer',
        ]);

        return response()->json(['incidents' => $this->useCases->incidents->list(
            $this->companyId(),
            $validated['status'] ?? null,
            isset($validated['weaning_order_id']) ? (int) $validated['weaning_order_id'] : null,
            isset($validated['birth_order_id']) ? (int) $validated['birth_order_id'] : null,
        )]);
    }

    public function resolveIncident(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate(['resolution' => 'required|string|max:1000']);

        return $this->guard(function () use ($request, $id, $validated): JsonResponse {
            $this->useCases->incidents->resolve($this->companyId(), $id, (string) $validated['resolution'], $request->user()?->id);

            return response()->json(['resolved' => true]);
        });
    }

    private function guard(callable $action): JsonResponse
    {
        try {
            return $action();
        } catch (MilestoneWeighingException $e) {
            return response()->json(['message' => $e->getMessage(), 'code' => $e->errorCode], 422);
        }
    }

    private function companyId(): int
    {
        return (int) $this->companyContext->getCompanyId();
    }
}

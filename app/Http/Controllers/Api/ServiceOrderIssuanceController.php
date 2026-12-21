<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Application\Services\PendingTactoFemales;
use App\Application\DTOs\ServiceOrders\IssueServiceOrdersDTO;
use App\Application\DTOs\ServiceOrders\RegisterServiceOrdersDTO;
use App\Application\UseCases\ServiceOrders\ServiceOrderIssuanceUseCases;
use App\Core\Enums\ServiceMethod;
use App\Core\ValueObjects\ServicePlaceChoice;
use App\Core\Interfaces\IServiceOrderRepository;
use App\Http\Controllers\Api\Concerns\ResolvesActiveCompany;
use App\Http\Controllers\Controller;
use App\Http\Requests\ServiceOrders\IssueServiceOrdersRequest;
use App\Http\Requests\ServiceOrders\PlaceDecisionRules;
use App\Http\Requests\ServiceOrders\RegisterServiceOrdersRequest;
use App\Http\Requests\ServiceOrders\UpdatePlannedServiceOrderRequest;
use App\Http\Resources\ServiceOrderResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** How a service order comes to exist: started or planned over its batches, or registered afterwards. */
class ServiceOrderIssuanceController extends Controller
{
    use ResolvesActiveCompany;

    public function __construct(
        private readonly ServiceOrderIssuanceUseCases $useCases,
        private readonly IServiceOrderRepository $orders
    ) {
    }

    public function issue(IssueServiceOrdersRequest $request): JsonResponse
    {
        $result = ($this->useCases->issue)(
            IssueServiceOrdersDTO::fromArray($request->validated(), $this->activeCompanyId(), (int) $request->user()->id)
        );

        return response()->json([
            'orders' => ServiceOrderResource::collection($result['orders']),
            'planned' => $result['planned'],
            'warnings' => $result['warnings'],
        ], 201);
    }

    public function register(RegisterServiceOrdersRequest $request): JsonResponse
    {
        $orders = ($this->useCases->register)(
            RegisterServiceOrdersDTO::fromArray($request->validated(), $this->activeCompanyId(), (int) $request->user()->id)
        );

        return response()->json(['orders' => ServiceOrderResource::collection($orders)], 201);
    }

    /** GET /service-orders/postpartum-rest: females of the batches that would enter without their rest after calving. */
    public function postpartumRest(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'batch_ids' => 'required|array|min:1',
            'batch_ids.*' => 'integer',
            'start_date' => 'required|date',
            'end_date' => 'nullable|date|after_or_equal:start_date',
            'service_method' => 'required|in:NATURAL,AI',
        ]);

        return response()->json(($this->useCases->postpartumRest)(
            array_map('intval', $validated['batch_ids']),
            ServiceMethod::from($validated['service_method']),
            substr((string) $validated['start_date'], 0, 10),
            isset($validated['end_date']) ? substr((string) $validated['end_date'], 0, 10) : null
        ));
    }

    /**
     * What would stop a service from starting on a batch on a day, what only needs attention and the
     * questions of its place with the answers given so far. GET and POST are the same read: the
     * answers travel in a body, and MCP clients can only GET.
     */
    public function startReview(Request $request): JsonResponse
    {
        $validated = $request->validate([
            // A planned order is reviewed as planned (its batches, place and bulls) with what changed (P8).
            'service_order_id' => 'sometimes|integer',
            'batch_id' => 'required_without:service_order_id|integer',
            'start_date' => 'required|date',
            'end_date' => 'nullable|date|after_or_equal:start_date',
            'service_method' => 'sometimes|in:NATURAL,AI',
            // Where the bulls go out and with which batches: the place review (P12).
            'paddock_id' => 'nullable|integer',
            'unregistered_place' => 'sometimes|boolean',
            'served_batch_ids' => 'nullable|array',
            'served_batch_ids.*' => 'integer',
            'male_caravan_ids' => 'nullable|array',
            'male_caravan_ids.*' => 'integer',
            // Kept for later: only what the heifers are for is asked now.
            'planning' => 'sometimes|boolean',
            'is_controlled_service' => 'sometimes|boolean',
            'selected_female_caravan_ids' => 'nullable|array',
            'selected_female_caravan_ids.*' => 'integer',
            // The answers given so far: one may open another question.
            ...PlaceDecisionRules::rules(),
        ]);
        $decisions = PlaceDecisionRules::read($validated['place_decisions'] ?? []);
        $startDate = substr((string) $validated['start_date'], 0, 10);
        $place = $request->has('paddock_id') || $request->has('unregistered_place')
            ? ServicePlaceChoice::fromInput($validated['paddock_id'] ?? null, $validated['unregistered_place'] ?? false)
            : null;

        if (isset($validated['service_order_id'])) {
            return response()->json($this->useCases->startReview->planned(
                (int) $validated['service_order_id'],
                $this->activeCompanyId(),
                $startDate,
                $place,
                $decisions,
                isset($validated['male_caravan_ids']) ? array_map('intval', $validated['male_caravan_ids']) : null,
                $request->boolean('planning')
            ));
        }

        return response()->json(($this->useCases->startReview)(
            (int) $validated['batch_id'],
            $this->activeCompanyId(),
            ServiceMethod::from($validated['service_method'] ?? ServiceMethod::NATURAL->value),
            $startDate,
            isset($validated['end_date']) ? substr((string) $validated['end_date'], 0, 10) : null,
            $place,
            array_map('intval', $validated['served_batch_ids'] ?? []),
            array_map('intval', $validated['male_caravan_ids'] ?? []),
            placeDecisions: $decisions,
            planning: $request->boolean('planning'),
            controlled: $request->boolean('is_controlled_service'),
            pickedIds: isset($validated['selected_female_caravan_ids']) ? array_map('intval', $validated['selected_female_caravan_ids']) : null
        ));
    }

    public function startPlanned(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'start_date' => 'required|date',
            // The answers to the plan differences (P8) and to the place review (P12).
            'paddock_id' => 'nullable|integer',
            'unregistered_place' => 'sometimes|boolean',
            'male_caravan_ids' => 'sometimes|array',
            'male_caravan_ids.*' => 'integer',
            ...PlaceDecisionRules::rules(),
        ]);
        $result = ($this->useCases->startPlanned)(
            $id,
            $this->activeCompanyId(),
            (int) $request->user()->id,
            $validated['start_date'],
            $request->has('paddock_id') || $request->has('unregistered_place')
                ? ServicePlaceChoice::fromInput($validated['paddock_id'] ?? null, $validated['unregistered_place'] ?? false)
                : null,
            array_key_exists('male_caravan_ids', $validated) ? array_map('intval', $validated['male_caravan_ids']) : null,
            PlaceDecisionRules::read($validated['place_decisions'] ?? [])
        );

        return response()->json(['order' => new ServiceOrderResource($result['order']), 'warnings' => $result['warnings']]);
    }

    public function updatePlanned(UpdatePlannedServiceOrderRequest $request, int $id): JsonResponse
    {
        $validated = $request->validated();
        $hasEmployeeId = array_key_exists('employee_id', $validated);
        $result = ($this->useCases->updatePlanned)(
            $id,
            $this->activeCompanyId(),
            (int) $request->user()->id,
            $validated['start_date'],
            $validated['end_date'] ?? null,
            $validated['observations'] ?? null,
            array_map('intval', $validated['male_caravan_ids'] ?? []),
            $hasEmployeeId,
            $hasEmployeeId && $validated['employee_id'] !== null ? (int) $validated['employee_id'] : null,
            PlaceDecisionRules::read($validated['place_decisions'] ?? [])
        );

        return response()->json(['order' => new ServiceOrderResource($result['order']), 'warnings' => $result['warnings']]);
    }

    /** Females that owe their tacto to an open order, so the sheet can warn before starting another. */
    public function pendingTactoFemales(PendingTactoFemales $pendingTacto): JsonResponse
    {
        $females = [];
        foreach ($pendingTacto->of(null, $this->activeCompanyId()) as $femaleId => $order) {
            $females[] = ['caravan_id' => $femaleId, ...$order];
        }

        return response()->json(['females' => $females]);
    }

    /** Bulls serving in an active order, so the sheets mark them instead of offering them as free. */
    public function busyBulls(): JsonResponse
    {
        return response()->json(['bulls' => $this->orders->findBullsInActiveOrders($this->activeCompanyId())]);
    }

    /** Bulls that left their last order for health and nothing cleared since: the selectors ask first. */
    public function bullsRetiredForHealth(): JsonResponse
    {
        return response()->json(['bulls' => $this->orders->findBullsRetiredForHealth($this->activeCompanyId())]);
    }

    /** Where these bulls were on a day, to fill in the trip of a registered service. */
    public function bullLocations(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'caravan_ids'   => 'required|array|min:1',
            'caravan_ids.*' => 'integer',
            'on_day'        => 'required|date',
            'moved_after'   => 'required|date',
        ]);

        return response()->json(['locations' => $this->orders->findBullLocations(
            array_map('intval', $validated['caravan_ids']),
            $this->activeCompanyId(),
            substr($validated['on_day'], 0, 10),
            substr($validated['moved_after'], 0, 10)
        )]);
    }
}

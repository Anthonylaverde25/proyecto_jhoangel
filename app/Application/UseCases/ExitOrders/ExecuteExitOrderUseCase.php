<?php

declare(strict_types=1);

namespace App\Application\UseCases\ExitOrders;

use App\Application\DTOs\ExitOrders\ExecuteExitOrderDTO;
use App\Application\DTOs\ExitOrders\ExitLineDTO;
use App\Application\Services\CaravanExitRecorder;
use App\Application\Services\OrderCompletionResolver;
use App\Core\Entities\ExitOrderEntity;
use App\Core\Interfaces\IExitOrderRepository;
use Illuminate\Support\Facades\DB;

/**
 * One load of an issued order left (ISSUED/PARTIAL → PARTIAL/EXECUTED). All or nothing per load
 * (E8): an animal that cannot leave leaves the whole load unwritten, with every row's error.
 */
final class ExecuteExitOrderUseCase
{
    public function __construct(
        private readonly IExitOrderRepository $orders,
        private readonly ExitOrderOfCompany $orderOfCompany,
        private readonly CaravanExitRecorder $exits,
        private readonly AddExitOrderDteUseCase $dtes,
        private readonly OrderCompletionResolver $completionResolver,
    ) {
    }

    public function __invoke(ExecuteExitOrderDTO $dto): ExitOrderEntity
    {
        return DB::transaction(function () use ($dto): ExitOrderEntity {
            $order = ($this->orderOfCompany)($dto->orderId, $dto->companyId);

            if ($dto->dte !== null) {
                $order->assertAcceptsDte();
            }

            $lines = $dto->keepAgreedPrices ? self::withAgreedPrices($order, $dto->lines) : $dto->lines;

            $exits = $this->exits->record(
                $order,
                $lines,
                $dto->exitDate,
                $dto->exitBatchId,
                ExitObservation::of($order),
                $dto->userId
            );
            $order->recordExits($dto->exitDate, $exits);
            if (!$order->getStatus()->isOpen()) {
                $order->recordCompletedBy($this->completionResolver->resolve(
                    $dto->companyId,
                    $dto->completedByEmployeeId,
                    $dto->userId,
                    $order->getEmployeeId()
                ));
            }
            $order = $this->orders->save($order, $dto->userId, null, ['exited' => count($exits), 'exit_date' => $dto->exitDate]);

            if ($dto->dte !== null) {
                $this->dtes->add($order, $dto->dte, $dto->userId);
                $order = ($this->orderOfCompany)($dto->orderId, $dto->companyId);
            }

            return $order;
        });
    }

    /**
     * The price is the sales submodule's: the load keeps what was agreed with the buyer for each
     * pending animal, and an animal without an agreed price leaves without one, for the
     * administration to complete. Weights, calves and the DTE are still the field's.
     *
     * @param list<ExitLineDTO> $lines
     * @return list<ExitLineDTO>
     */
    private static function withAgreedPrices(ExitOrderEntity $order, array $lines): array
    {
        return array_map(fn (ExitLineDTO $line) => new ExitLineDTO(
            $line->caravanId,
            $line->weightKg,
            $order->pendingLine($line->caravanId)?->getPricePerKg(),
            null,
            $line->calfDecision,
            $line->weightEstimated,
        ), $lines);
    }
}

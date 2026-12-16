<?php

declare(strict_types=1);

namespace App\Application\Services;

use App\Core\Entities\ServiceOrderEntity;
use App\Core\Enums\ServiceOrderStatus;
use App\Core\Interfaces\IServiceOrderRepository;
use App\Core\ValueObjects\Place\PlaceDecision;
use App\Core\ValueObjects\Place\PlaceGroup;

/**
 * The planned services given up by the batches that enter another one (H1), inside the place review:
 * which plans end, and what to do with each bull of a plan that ends whole. A bull that cannot
 * enter is told with its reason and asks nothing.
 *
 * Bulls are only asked about when the batch joins a service already running: at a start the user
 * picks them.
 */
final class PlannedServiceReview
{
    public function __construct(
        private readonly IServiceOrderRepository $orders,
        private readonly PlannedOrderAbsorber $absorber,
        private readonly JoinableServices $services,
    ) {
    }

    /**
     * @param list<int> $enteringBatchIds the batches that enter the service of this place
     * @param array<int, array{order: ServiceOrderEntity, place: string}> $elsewhere batches moved out that enter another service
     * @param int|null $orderId the order of this place: running (a move) or planned (its start)
     * @return list<array{batch_id: int, place: string, plan: array<string, mixed>}> one per plan given up
     */
    public function read(array $enteringBatchIds, array $elsewhere, ?int $orderId, string $place, string $date, int $companyId): array
    {
        $order = $orderId !== null ? $this->orders->findById($orderId, $companyId) : null;
        $running = $order?->getStatus() === ServiceOrderStatus::APPROVED ? $order : null;

        $found = [];
        foreach ($enteringBatchIds as $batchId) {
            foreach ($this->absorber->preview($batchId, $running, $enteringBatchIds, $date, $companyId, $orderId) as $plan) {
                $found[] = ['batch_id' => $batchId, 'place' => $place, 'plan' => $plan];
            }
        }
        foreach ($elsewhere as $batchId => $target) {
            $together = array_keys(array_filter($elsewhere, static fn (array $other): bool => $other['order']->getId() === $target['order']->getId()));
            foreach ($this->absorber->preview($batchId, $target['order'], $together, $date, $companyId, $orderId) as $plan) {
                $found[] = ['batch_id' => $batchId, 'place' => $target['place'], 'plan' => $plan];
            }
        }

        // Two batches of the same plan end it once.
        $unique = [];
        foreach ($found as $row) {
            $key = $row['plan']['action'] === PlannedOrderAbsorber::CANCEL ? "order:{$row['plan']['order_id']}" : "{$row['plan']['order_id']}:{$row['batch_id']}";
            $unique[$key] ??= $row;
        }

        return array_values($unique);
    }

    /**
     * One question per bull that may go with its batch; a bull that cannot is only told.
     *
     * @param array{batch_id: int, place: string, plan: array<string, mixed>} $row
     * @return list<PlaceGroup>
     */
    public function questions(array $row, string $batchName): array
    {
        $plan = $row['plan'];
        $ends = "El servicio planificado {$plan['code']} de {$batchName} se anula.";
        $groups = [];
        foreach ($plan['bulls'] as $bull) {
            $groups[] = new PlaceGroup(
                "plan_bull:{$plan['order_id']}:{$bull['id']}",
                PlaceGroup::PLAN_BULL,
                PlaceGroup::DECIDE,
                $row['batch_id'],
                $batchName,
                "{$ends} ¿Qué hacemos con {$bull['tag']}, su toro?",
                [['id' => $bull['id'], 'tag' => $bull['tag']]],
                [PlaceGroup::BULL_GOES, PlaceGroup::BULL_STAYS],
            );
        }
        foreach ($plan['skipped_bulls'] as $bull) {
            $groups[] = new PlaceGroup(
                "plan_bull:{$plan['order_id']}:{$bull['id']}",
                PlaceGroup::PLAN_BULL,
                PlaceGroup::INFO,
                $row['batch_id'],
                $batchName,
                "{$ends} {$bull['tag']} no va: {$bull['reason']}",
                [['id' => $bull['id'], 'tag' => $bull['tag'], 'reason' => $bull['reason']]],
            );
        }

        return $groups;
    }

    /** The bull a «plan_bull:{order}:{bull}» answer sends with its batch, or null. */
    public static function bullGoing(PlaceDecision $decision): ?int
    {
        return $decision->action === PlaceGroup::BULL_GOES && preg_match('/^plan_bull:\d+:(\d+)$/', $decision->group, $m) === 1 ? (int) $m[1] : null;
    }

    /**
     * What happens to the plan, for «Qué va a pasar».
     *
     * @param array{batch_id: int, place: string, plan: array<string, mixed>} $row
     * @param list<int> $bullsGoing
     */
    public static function sentence(array $row, string $batchName, array $bullsGoing): string
    {
        $plan = $row['plan'];
        if ($plan['action'] === PlannedOrderAbsorber::DROP_BATCH) {
            return "{$batchName} sale del servicio planificado {$plan['code']}, que sigue para sus otros lotes.";
        }
        $tags = array_column(array_filter($plan['bulls'], static fn (array $bull): bool => in_array($bull['id'], $bullsGoing, true)), 'tag');
        $bulls = $tags === [] ? '' : ' ' . implode(', ', $tags) . (count($tags) === 1 ? ' va' : ' van') . " con el lote a {$row['place']}.";

        return "El servicio planificado {$plan['code']} se anula.{$bulls}";
    }

    /** The only service a batch would meet in that paddock */
    public function serviceIn(int $paddockId, int $companyId): ?ServiceOrderEntity
    {
        $services = array_values($this->services->in($paddockId, $companyId));

        return count($services) === 1 ? $services[0] : null;
    }
}

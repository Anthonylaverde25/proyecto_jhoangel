<?php

declare(strict_types=1);

namespace App\Application\UseCases\EntryOrders;

use App\Core\Entities\EntryOrderEntity;
use App\Core\Exceptions\EntryOrderDomainException;
use App\Core\Interfaces\IEntryOrderRepository;

/**
 * Marks a deviation from the plan as seen, with a note when there is one ("el lote estaba lleno").
 * Nothing moves: the animals stay where they entered.
 */
final class ReviewEntryOrderDeviationUseCase
{
    public function __construct(private readonly IEntryOrderRepository $repository)
    {
    }

    /**
     * @throws EntryOrderDomainException
     */
    public function __invoke(int $id, int $deviationId, int $companyId, ?int $userId, ?string $note): EntryOrderEntity
    {
        $order = $this->repository->findById($id, $companyId) ?? throw EntryOrderDomainException::notFound();

        $deviation = $order->reviewDeviation($deviationId, $note, $userId);

        return $this->repository->save($order, $userId, $deviation->getReviewNote(), [
            'deviation_reviewed' => $deviation->getKind()->value,
            'deviation_id' => $deviation->getId(),
        ]);
    }
}

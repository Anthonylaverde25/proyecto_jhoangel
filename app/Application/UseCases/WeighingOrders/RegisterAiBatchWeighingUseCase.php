<?php

declare(strict_types=1);

namespace App\Application\UseCases\WeighingOrders;

use App\Application\DTOs\RegisterBatchWeighingDTO;
use App\Core\Entities\WeighingOrderEntity;
use App\Core\Exceptions\WeighingOrderDomainException;

/**
 * The batch weighing of the screen, from an AI channel: what the review refuses (an external batch,
 * the same weighing twice) is refused here too, since time passes between the review and the yes.
 */
final class RegisterAiBatchWeighingUseCase
{
    public function __construct(
        private readonly PreviewBatchWeighingUseCase $preview,
        private readonly RegisterBatchWeighingUseCase $register,
    ) {}

    /** @throws WeighingOrderDomainException */
    public function __invoke(RegisterBatchWeighingDTO $dto): WeighingOrderEntity
    {
        ($this->preview)($dto);

        return ($this->register)($dto);
    }
}

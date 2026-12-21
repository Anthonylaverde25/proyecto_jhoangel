<?php

declare(strict_types=1);

namespace App\Application\UseCases\Paddocks;

use App\Application\Services\ServiceEntryAnswers;
use App\Application\Services\ServiceOrderPaddockFollower;
use App\Core\Enums\PaddockStayExitSource;
use App\Core\Enums\PaddockStaySource;
use App\Core\Exceptions\PaddockException;
use App\Core\Interfaces\IPaddockRepository;
use App\Core\ValueObjects\PaddockMovePreview;
use Illuminate\Support\Facades\DB;

/**
 * The only way a batch changes paddock: closes its open stay on the date and opens the new one on
 * the same date, in one transaction. A null paddock takes the batch out of every paddock (it is
 * then its own space again). A service order serving the batch follows it (P22) unless the bulls
 * are said to stay.
 */
final class MoveBatchToPaddockUseCase
{
    public function __construct(
        private readonly IPaddockRepository $paddocks,
        private readonly PaddockMovePlanner $planner,
        private readonly ServiceOrderPaddockFollower $follower,
    ) {
    }

    /**
     * The move alone, for callers that already reviewed the place. A batch with females that ends up
     * with bulls and no answer is refused.
     */
    public function __invoke(
        int $batchId,
        ?int $paddockId,
        string $date,
        int $companyId,
        ?int $userId,
        PaddockStaySource $source = PaddockStaySource::MANUAL,
        ?bool $bullsGo = null,
        bool $followService = true,
        ServiceEntryAnswers $answers = new ServiceEntryAnswers(),
        ?int $joinOrderId = null,
        ?array $bullIdsGoing = null,
        ?bool $sameDayTogether = null,
    ): PaddockMovePreview {
        return DB::transaction(function () use ($batchId, $paddockId, $date, $companyId, $userId, $source, $bullsGo, $followService, $answers, $joinOrderId, $bullIdsGoing, $sameDayTogether) {
            $move = $this->planner->plan($batchId, $paddockId, $date, $companyId, [], $joinOrderId);
            if ($followService) {
                self::requireJoinChoice([$move]);
            }
            $this->apply($move, $companyId, $userId, $source);
            if ($followService) {
                $this->follower->afterMove([$batchId], $paddockId, $move->date, $companyId, $userId, $source, $bullsGo, $answers, $joinOrderId, $bullIdsGoing, $sameDayTogether);
            }

            return $move;
        });
    }

    /**
     * Several services in the target paddock (a juntada) and a batch without bulls of its own: it
     * joins one of them, which the user has to say.
     *
     * @param list<PaddockMovePreview> $moves
     */
    public static function requireJoinChoice(array $moves): void
    {
        foreach ($moves as $move) {
            if ($move->joinsService !== null && $move->joinsService['order_id'] === null) {
                throw PaddockException::on('join_order_id', $move->warnings[array_key_last($move->warnings) ?? 0] ?? 'Elegí a qué servicio se suma el lote.');
            }
        }
    }

    /** Writes a planned move. Callers own the transaction. */
    public function apply(PaddockMovePreview $move, int $companyId, ?int $userId, PaddockStaySource $source): void
    {
        if ($move->from !== null) {
            $exit = $move->to !== null ? PaddockStayExitSource::MOVED : PaddockStayExitSource::MANUAL;
            $this->paddocks->closeStay($move->from->id, $companyId, $move->date, $exit);
        }
        if ($move->to !== null) {
            $this->paddocks->openStay($companyId, $move->batch->id, (int) $move->to->id, $move->date, $source, $userId);
        }
    }
}

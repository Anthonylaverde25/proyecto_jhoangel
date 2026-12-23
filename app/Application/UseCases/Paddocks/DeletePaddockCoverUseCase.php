<?php

declare(strict_types=1);

namespace App\Application\UseCases\Paddocks;

use App\Core\Entities\PaddockCoverEntity;
use App\Core\Interfaces\IPaddockCoverRepository;
use App\Core\Interfaces\IPaddockRepository;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/**
 * Takes out a cover recorded by mistake. When it is the current one, the use it closed is current
 * again: the paddock is left as it was before recording it.
 */
final class DeletePaddockCoverUseCase
{
    public function __construct(
        private readonly IPaddockRepository $paddocks,
        private readonly IPaddockCoverRepository $covers,
    ) {
    }

    public function __invoke(int $paddockId, int $coverId, int $companyId): void
    {
        DB::transaction(function () use ($paddockId, $coverId, $companyId): void {
            $this->paddocks->findForUpdate($paddockId, $companyId) ?? throw new ModelNotFoundException('El potrero no existe.');
            $all = $this->covers->ofPaddock($paddockId, $companyId);
            $cover = $this->first($all, static fn (PaddockCoverEntity $c): bool => $c->id === $coverId)
                ?? throw new ModelNotFoundException('Ese uso del potrero no existe.');

            $this->covers->delete($coverId, $companyId);

            $closed = $cover->isOpen() && $cover->startedOn !== null
                ? $this->first($all, static fn (PaddockCoverEntity $c): bool => $c->endedOn === $cover->startedOn)
                : null;
            if ($closed !== null) {
                $this->covers->reopen((int) $closed->id, $companyId);
            }
        });
    }

    /** @param list<PaddockCoverEntity> $covers */
    private function first(array $covers, callable $matches): ?PaddockCoverEntity
    {
        foreach ($covers as $cover) {
            if ($matches($cover)) {
                return $cover;
            }
        }

        return null;
    }
}

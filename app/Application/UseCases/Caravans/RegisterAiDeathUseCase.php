<?php

declare(strict_types=1);

namespace App\Application\UseCases\Caravans;

use App\Application\DTOs\AiDeathResultDTO;
use App\Application\DTOs\Caravans\RegisterDeathDTO;
use App\Core\Enums\DeathSource;
use App\Core\Exceptions\RegisterDeathException;
use App\Core\Interfaces\IBatchRepository;
use App\Core\Interfaces\ICaravanRepository;
use App\Core\Interfaces\IDeathCauseRepository;

/**
 * The death of one own caravan, recorded by an AI client (assistant, MCP, WhatsApp) after the user
 * confirmed it. Every rule of "Registrar muerte" applies, through RegisterDeathUseCase; this only
 * marks the record as written by AI and returns what changed, to repeat it back.
 */
final class RegisterAiDeathUseCase
{
    public function __construct(
        private readonly ICaravanRepository $caravans,
        private readonly IBatchRepository $batches,
        private readonly IDeathCauseRepository $causes,
        private readonly RegisterDeathUseCase $registerDeath,
    ) {
    }

    /**
     * @throws RegisterDeathException
     */
    public function __invoke(
        int $caravanId,
        string $deathDate,
        int $deathCauseId,
        ?string $observations,
        ?int $deathBatchId,
        int $companyId,
        ?int $userId,
    ): AiDeathResultDTO {
        // The company scope of the model applies here: another company's caravan is not found.
        $caravan = $this->caravans->findById($caravanId)
            ?? throw RegisterDeathException::on('caravan_id', 'La caravana no existe en esta empresa.');
        $fromBatchId = $caravan->getBatchId();

        $dead = ($this->registerDeath)(new RegisterDeathDTO(
            caravanIds: [$caravanId],
            deathDate: $deathDate,
            deathCauseId: $deathCauseId,
            observations: $observations,
            deathBatchId: $deathBatchId,
            companyId: $companyId,
            userId: $userId,
            source: DeathSource::AI,
        ));

        $after = $dead[0] ?? $caravan;
        $cause = $this->causes->findActiveById($deathCauseId);

        return new AiDeathResultDTO(
            caravanId: $caravanId,
            identification: $caravan->label(),
            deathDate: $deathDate,
            causeName: (string) ($cause['name'] ?? ''),
            fromBatchName: $fromBatchId !== null ? $this->batches->findById($fromBatchId)?->getName() : null,
            deathBatchName: $after->getBatchId() !== null ? $this->batches->findById($after->getBatchId())?->getName() : null,
            observations: $observations,
        );
    }
}

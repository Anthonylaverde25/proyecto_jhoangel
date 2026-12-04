<?php

declare(strict_types=1);

namespace App\Application\UseCases\ServiceOrders;

use App\Application\Services\PendingTactoFemales;
use App\Application\Services\PostpartumRestReview;
use App\Core\Enums\ReproductiveAptitudeStatus;
use App\Core\Enums\ServiceMethod;
use App\Core\Exceptions\ServiceOrderDomainException;
use App\Core\Interfaces\IBatchRepository;
use App\Core\Interfaces\ICaravanRepository;
use App\Core\Interfaces\IServiceOrderRepository;
use App\Core\Services\BullServiceFitnessPolicy;
use App\Core\Services\ServiceStartPolicy;

/**
 * "¿Puedo largar los toros a este lote tal día?": what would stop a service from starting on the
 * batch and what only needs attention, with the same rules and messages that starting it applies.
 * Read only: nothing is started or changed.
 *
 * Blockers: the batch cannot take a service (external, not Cría, a service running, an order not
 * closed), no empty female to serve, no fit bull free (natural service), females held by another
 * running service. Warnings: the postpartum rest, females owing a tacto elsewhere, females the
 * owner excluded, bulls admitted without a sanitary evaluation.
 */
final class ReviewServiceStartUseCase
{
    private const NAMED = 5;

    public function __construct(
        private readonly IBatchRepository $batches,
        private readonly ICaravanRepository $caravans,
        private readonly IServiceOrderRepository $orders,
        private readonly ServiceStartPolicy $startPolicy,
        private readonly BullServiceFitnessPolicy $fitness,
        private readonly PendingTactoFemales $pendingTacto,
        private readonly PostpartumRestReview $postpartumRest
    ) {
    }

    /**
     * @return array<string, mixed>
     *
     * @throws ServiceOrderDomainException when the batch does not exist
     */
    public function __invoke(int $batchId, int $companyId, ServiceMethod $method, string $startDate, ?string $endDate): array
    {
        $batch = $this->batches->findById($batchId);
        if ($batch === null) {
            throw ServiceOrderDomainException::domainError("El lote con ID {$batchId} no existe.");
        }

        $blockers = [];
        $warnings = [];
        $natural = $method->needsBulls();

        try {
            $this->startPolicy->assertBatchCanStartService($batch, $this->orders->findUnclosedOrderOnBatch($batchId));
        } catch (ServiceOrderDomainException $e) {
            $blockers[] = ['code' => 'BATCH', 'message' => $e->getMessage()];
        }

        // Natural service exposes every empty female of the batch; AI only the eligible ones.
        $femaleIds = $this->caravans->findServiceableFemaleIdsInBatch($batchId, !$natural);
        $excluded = $this->caravans->findBreedingExcludedFemaleIdsInBatch($batchId);
        if ($femaleIds === []) {
            $blockers[] = ['code' => 'NO_FEMALES', 'message' => "El lote '{$batch->getName()}' no tiene vientres vacíos para servir."];
        }

        $held = $this->orders->findActiveOrdersByCaravans($femaleIds, $companyId);
        if ($held !== []) {
            $blockers[] = ['code' => 'FEMALES_IN_SERVICE', 'message' => 'Están en otro servicio en curso: ' . $this->tags($held) . '.'];
        }

        $bulls = $natural ? $this->bulls($companyId) : null;
        if ($bulls !== null && $bulls['fit'] === 0) {
            $blockers[] = ['code' => 'NO_FIT_BULLS', 'message' => 'No hay toros aptos libres: todos están en otro servicio, excluidos o no aptos.'];
        }
        if ($bulls !== null && $bulls['without_evaluation'] !== []) {
            $warnings[] = [
                'code' => 'BULLS_WITHOUT_EVALUATION',
                'message' => $this->withoutEvaluationMessage($bulls['without_evaluation'], $bulls['fit']),
            ];
        }

        $pending = $this->pendingTacto->of($femaleIds, $companyId);
        if ($pending !== []) {
            $warnings[] = [
                'code' => 'PENDING_TACTO',
                'message' => 'Tienen el tacto pendiente en otra orden: ' . $this->pendingTacto->describe($pending) . '. '
                    . ($natural
                        ? 'En monta entran igual: comparten el potrero con los toros.'
                        : 'No se pueden elegir hasta cargar su tacto.'),
            ];
        }

        if ($excluded !== []) {
            $warnings[] = [
                'code' => 'EXCLUDED_FEMALES',
                'message' => 'Excluidas de reproducción por el dueño: ' . $this->tags($excluded) . '. '
                    . ($natural ? 'En monta comparten el potrero igual.' : 'Quedan fuera de la inseminación.'),
            ];
        }

        $rest = $this->rest($femaleIds, $method, $startDate, $endDate);
        if ($rest['not_rested'] !== []) {
            $warnings[] = ['code' => 'POSTPARTUM_REST', 'message' => $this->restMessage($rest)];
        }

        return [
            'batch' => ['id' => $batchId, 'name' => $batch->getName()],
            'service_method' => $method->value,
            'start_date' => $startDate,
            'end_date' => $endDate,
            'can_start' => $blockers === [],
            'blockers' => $blockers,
            'warnings' => $warnings,
            'females' => [
                'empty' => count($femaleIds),
                'excluded' => count($excluded),
                'pending_tacto' => count($pending),
            ],
            'bulls' => $bulls === null ? null : [
                'fit_free' => $bulls['fit'],
                'without_evaluation' => count($bulls['without_evaluation']),
                'in_other_service' => $bulls['busy'],
                'not_admitted' => $bulls['not_admitted'],
            ],
            'postpartum_rest' => $rest,
        ];
    }

    /**
     * @return array{fit: int, without_evaluation: string[], busy: int, not_admitted: int}
     */
    private function bulls(int $companyId): array
    {
        $busy = array_column($this->orders->findBullsInActiveOrders($companyId), 'caravan_id');
        $fit = 0;
        $withoutEvaluation = [];
        $notAdmitted = 0;
        $inOtherService = 0;

        foreach ($this->caravans->findBreedingMales($companyId) as $bullId => $tag) {
            if (in_array($bullId, $busy, true)) {
                $inOtherService++;
                continue;
            }
            try {
                $status = $this->fitness->assertFit($bullId, $companyId, $tag);
            } catch (ServiceOrderDomainException) {
                $notAdmitted++;
                continue;
            }
            $fit++;
            if ($status !== ReproductiveAptitudeStatus::APT) {
                $withoutEvaluation[] = $tag;
            }
        }

        return ['fit' => $fit, 'without_evaluation' => $withoutEvaluation, 'busy' => $inOtherService, 'not_admitted' => $notAdmitted];
    }

    /**
     * @param int[] $femaleIds
     * @return array{rest_days: int, not_rested: list<array<string, mixed>>, all_rested_from: ?string, not_completing_before_end: int}
     */
    private function rest(array $femaleIds, ServiceMethod $method, string $startDate, ?string $endDate): array
    {
        $flagged = $this->postpartumRest->review($femaleIds, $method, $startDate, $endDate);
        $restDays = $this->postpartumRest->restDays();
        $females = array_map(static fn (array $f): array => [
            ...$f,
            'missing_rest_days' => $restDays - $f['days_since_calving'],
        ], PostpartumRestReview::toArray($flagged));

        $fitFrom = array_column($females, 'fit_from');

        return [
            'rest_days' => $restDays,
            'not_rested' => $females,
            'all_rested_from' => $fitFrom === [] ? null : max($fitFrom),
            // Only known when the withdrawal day was given.
            'not_completing_before_end' => $endDate === null
                ? 0
                : count(array_filter($females, static fn (array $f): bool => $f['status'] === 'NOT_FIT_IN_SERVICE')),
        ];
    }

    /**
     * @param array{rest_days: int, not_rested: list<array<string, mixed>>, all_rested_from: ?string, not_completing_before_end: int} $rest
     */
    private function restMessage(array $rest): string
    {
        $count = count($rest['not_rested']);
        $message = ($count === 1 ? '1 vaca no completa' : "{$count} vacas no completan")
            . " los {$rest['rest_days']} días de descanso después del parto ese día; todas lo completan el "
            . date('d/m/Y', (int) strtotime((string) $rest['all_rested_from'])) . '.';

        if ($rest['not_completing_before_end'] > 0) {
            $message .= " {$rest['not_completing_before_end']} no lo completan antes del retiro de los toros: para incluirlas hay que confirmarlo al iniciar.";
        }

        return $message;
    }

    /**
     * "27 de los 32 toros aptos libres entran con aviso, sin evaluación sanitaria completa: TR-009, … y 22 más."
     *
     * @param string[] $tags
     */
    private function withoutEvaluationMessage(array $tags, int $fit): string
    {
        $count = count($tags);
        $others = $count - min($count, self::NAMED);
        $who = $count === $fit
            ? ($count === 1 ? 'El único toro apto libre entra' : "Los {$count} toros aptos libres entran")
            : ($count === 1 ? "1 de los {$fit} toros aptos libres entra" : "{$count} de los {$fit} toros aptos libres entran");

        return "{$who} con aviso, sin evaluación sanitaria completa: "
            . implode(', ', array_slice($tags, 0, self::NAMED)) . ($others > 0 ? " y {$others} más" : '') . '.';
    }

    /**
     * @param int[] $caravanIds
     */
    private function tags(array $caravanIds): string
    {
        $named = [];
        foreach (array_slice(array_values($caravanIds), 0, self::NAMED) as $id) {
            $named[] = $this->caravans->findById((int) $id)?->getIdentification()->getValue() ?? "#{$id}";
        }
        $others = count($caravanIds) - count($named);

        return implode(', ', $named) . ($others > 0 ? " y {$others} más" : '');
    }
}

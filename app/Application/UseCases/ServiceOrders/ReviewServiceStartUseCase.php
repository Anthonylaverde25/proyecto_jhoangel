<?php

declare(strict_types=1);

namespace App\Application\UseCases\ServiceOrders;

use App\Application\Services\HeiferDestinationReview;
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
use App\Application\Services\ServiceOutcomeDescriber;
use App\Application\Services\ServicePlaceReview;
use App\Core\Entities\ServiceOrderEntity;
use App\Core\Enums\ServiceOrderStatus;
use App\Core\Interfaces\IPaddockRepository;
use App\Core\Interfaces\IServicePlaceReader;
use App\Core\ValueObjects\Place\PlaceDecision;
use App\Core\ValueObjects\Place\PlaceGroup;
use App\Core\ValueObjects\ServicePlaceChoice;

/**
 * "¿Puedo largar los toros a este lote tal día?": what would stop a service from starting on the
 * batch and what only needs attention, with the same rules and messages that starting it applies.
 * Read only: nothing is started or changed.
 *
 * Blockers: a batch cannot take a service (external, neither Cría nor Recría, a service running, an
 * order not closed), no empty female to serve, no fit bull free (natural service), females held by another
 * running service, and what the place itself stops (another order, quarantine, fertile males).
 * Warnings: the postpartum rest, females owing a tacto elsewhere, females the owner excluded (AI),
 * bulls admitted without a sanitary evaluation.
 *
 * A natural service also gets the place review (P12): the groups standing where the bulls go out,
 * each with the options the start takes, the answers given so far and what each one leads to. A planned order adds what changed since it was planned (P8).
 *
 * Where the place is not asked about (planning ahead, AI, a controlled service) it only asks what
 * the heifers with another destination are for now.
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
        private readonly PostpartumRestReview $postpartumRest,
        private readonly ServicePlaceReview $placeReview,
        private readonly IServicePlaceReader $placeReader,
        private readonly IPaddockRepository $paddocks,
        private readonly ServiceOutcomeDescriber $describer,
        private readonly HeiferDestinationReview $heiferReview
    ) {
    }

    /**
     * The review of a planned order on the day it would start: its batches, place and bulls as
     * planned, and the differences between the plan and today (P8).
     *
     * @param list<PlaceDecision> $placeDecisions
     * @param list<int>|null $maleIds the bulls on the day, when the user changed the planned ones
     * @return array<string, mixed>
     *
     * @throws ServiceOrderDomainException when the order is not a planned one of the company
     */
    public function planned(int $orderId, int $companyId, string $startDate, ?ServicePlaceChoice $place = null, array $placeDecisions = [], ?array $maleIds = null, bool $planning = false): array
    {
        $order = $this->orders->findById($orderId, $companyId);
        if ($order === null || $order->getStatus() !== ServiceOrderStatus::PLANNED) {
            throw ServiceOrderDomainException::domainError('La orden no está planificada.');
        }
        $batchIds = $this->orders->servedBatchIdsOf($orderId);
        $plannedPaddockId = $this->placeReader->plannedPaddockOf($orderId, $companyId);
        $place ??= $plannedPaddockId !== null ? ServicePlaceChoice::paddock($plannedPaddockId) : ServicePlaceChoice::whereTheBatchIs();

        $review = $this($batchIds[0], $companyId, $order->getServiceMethod(), $startDate, $order->getPlannedEndDate(), $place, array_slice($batchIds, 1), $maleIds ?? $order->getMaleCaravanIds(), $orderId, $placeDecisions, $planning, $order->isControlledService(), $order->isControlledService() || $order->getServiceMethod()->picksFemalesIndividually() ? $order->getFemaleCaravanIds() : null);
        $review['plan_differences'] = $this->planDifferences($order, $batchIds, $plannedPaddockId, $companyId);

        return $review;
    }

    /**
     * @param list<int> $otherServedBatchIds
     * @param list<int> $maleIds the bulls chosen so far: never a conflict of their own place
     * @param list<PlaceDecision> $placeDecisions the answers given so far to the place review
     * @param bool $planning the order is kept for later: its place is asked about on the day
     * @param list<int>|null $pickedIds the females picked one by one, when they already are
     * @return array<string, mixed>
     *
     * @throws ServiceOrderDomainException when a batch does not exist
     */
    public function __invoke(
        int $batchId,
        int $companyId,
        ServiceMethod $method,
        string $startDate,
        ?string $endDate,
        ?ServicePlaceChoice $place = null,
        array $otherServedBatchIds = [],
        array $maleIds = [],
        ?int $orderId = null,
        array $placeDecisions = [],
        bool $planning = false,
        bool $controlled = false,
        ?array $pickedIds = null
    ): array {
        $batch = $this->batches->findById($batchId);
        if ($batch === null) {
            throw ServiceOrderDomainException::domainError("El lote con ID {$batchId} no existe.");
        }

        $blockers = [];
        $warnings = [];
        $natural = $method->needsBulls();

        $servedIds = array_values(array_unique([$batchId, ...$otherServedBatchIds]));
        $read = $natural && !$planning && !$controlled
            ? $this->placeReview->read($servedIds, $place ?? ServicePlaceChoice::whereTheBatchIs(), $startDate, $companyId, $maleIds, $placeDecisions, $orderId)
            : null;

        $startingCode = $orderId !== null ? $this->orders->findById($orderId, $companyId)?->getCode() : null;
        // Every batch the service is for, the ones the user just said enter it too.
        $femaleIds = [];
        $excluded = [];
        foreach ($read !== null ? $read['plan']->servedBatchIds : $servedIds as $servedId) {
            $served = $servedId === $batchId ? $batch : $this->batches->findById($servedId);
            if ($served === null) {
                throw ServiceOrderDomainException::domainError("El lote con ID {$servedId} no existe.");
            }
            try {
                $this->startPolicy->assertBatchCanStartService($served, $this->orders->findUnclosedOrderOnBatch($servedId, $orderId), startingCode: $startingCode);
            } catch (ServiceOrderDomainException $e) {
                $blockers[] = ['code' => 'BATCH', 'message' => $e->getMessage()];
            }
            // Natural service exposes every empty female of the batch; AI only the eligible ones.
            $females = $this->caravans->findServiceableFemaleIdsInBatch($servedId, !$natural);
            // With no animals yet it waits for them, as long as another batch has someone to serve.
            if ($females === [] && in_array($servedId, $servedIds, true) && (count($servedIds) === 1 || $this->caravans->countByBatch($servedId) > 0)) {
                $blockers[] = ['code' => 'NO_FEMALES', 'message' => "El lote '{$served->getName()}' no tiene vientres vacíos para servir."];
            }
            array_push($femaleIds, ...$females);
            array_push($excluded, ...$this->caravans->findBreedingExcludedFemaleIdsInBatch($servedId));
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

        // In natural service the place review asks for a decision on them instead.
        if ($excluded !== [] && !$natural) {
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

        $placeReview = null;
        if ($read !== null) {
            foreach ($read['groups'] as $group) {
                if ($group->severity === PlaceGroup::BLOCK) {
                    $blockers[] = ['code' => 'PLACE', 'group' => $group->key, 'message' => $group->message];
                }
            }
            $placeReview = [
                'paddock' => $read['snapshot']->paddockId === null ? null : ['id' => $read['snapshot']->paddockId, 'name' => $read['snapshot']->paddockName],
                ...$this->describer->describe($read, $placeDecisions, count($maleIds), $companyId),
            ];
        }

        if ($read === null) {
            $heifers = $this->heiferReview->read($servedIds, $placeDecisions, $startDate, $companyId, $orderId, $planning, [], $pickedIds);
            $placeReview = $heifers['groups'] === [] && $heifers['heifers'] === [] ? null : [
                'paddock' => null,
                ...HeiferDestinationReview::describe($heifers, $planning),
                'exposure' => ['bulls' => count($maleIds), 'females' => count($pickedIds ?? $femaleIds)],
            ];
        }

        return [
            'batch' => ['id' => $batchId, 'name' => $batch->getName()],
            'place' => $placeReview,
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
     * What changed between the plan and today, each with the ways the user may answer it (P8).
     *
     * @param list<int> $batchIds
     * @return list<array<string, mixed>>
     */
    private function planDifferences(ServiceOrderEntity $order, array $batchIds, ?int $plannedPaddockId, int $companyId): array
    {
        $differences = [];

        if ($plannedPaddockId !== null) {
            $today = $this->paddocks->openStayOf($batchIds[0], $companyId)?->paddockId;
            if ($today !== $plannedPaddockId) {
                $planned = $this->paddocks->findById($plannedPaddockId, $companyId)?->name ?? "#{$plannedPaddockId}";
                $now = $today !== null ? ($this->paddocks->findById($today, $companyId)?->name ?? "#{$today}") : null;
                $differences[] = [
                    'code' => 'PADDOCK',
                    'message' => $now !== null
                        ? "El plan era hacerlo en {$planned}; el lote está en {$now}."
                        : "El plan era hacerlo en {$planned}; el lote no está en ningún potrero cargado.",
                    'planned' => ['id' => $plannedPaddockId, 'name' => $planned],
                    'today' => $today === null ? null : ['id' => $today, 'name' => $now],
                    'options' => ['STAY_WHERE_IT_IS', 'MOVE_TO_PLANNED'],
                ];
            }
        }

        $individually = $order->isControlledService() || $order->getServiceMethod()->picksFemalesIndividually();
        $todayFemales = [];
        foreach ($batchIds as $batchId) {
            array_push($todayFemales, ...$this->caravans->findServiceableFemaleIdsInBatch($batchId, $individually));
        }
        $plannedHeads = count($order->getFemaleCaravanIds());
        if (!$individually && $plannedHeads !== count($todayFemales)) {
            $differences[] = [
                'code' => 'HEADS',
                'message' => 'El plan tenía ' . $this->vientres($plannedHeads) . '; hoy hay ' . $this->vientres(count($todayFemales)) . ' para servir.',
                'planned' => $plannedHeads,
                'today' => count($todayFemales),
                'options' => [],
            ];
        }

        foreach ($order->getMaleCaravanIds() as $bullId) {
            $tag = $this->caravans->findById($bullId)?->getIdentification()->getValue() ?? "#{$bullId}";
            try {
                $this->fitness->assertFit($bullId, $companyId, $tag);
            } catch (ServiceOrderDomainException $e) {
                $differences[] = [
                    'code' => 'BULL_NOT_FIT',
                    'message' => "{$tag} ya no puede entrar: {$e->getMessage()}",
                    'bull' => ['id' => $bullId, 'tag' => $tag],
                    'options' => ['REMOVE', 'PICK_OTHER'],
                ];
            }
        }

        return $differences;
    }

    private function vientres(int $count): string
    {
        return $count === 1 ? '1 vientre' : "{$count} vientres";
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

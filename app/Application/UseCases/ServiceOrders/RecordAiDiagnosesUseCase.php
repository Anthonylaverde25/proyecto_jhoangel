<?php

declare(strict_types=1);

namespace App\Application\UseCases\ServiceOrders;

use App\Application\DTOs\RegisterGestationDiagnosisDTO;
use App\Application\DTOs\ServiceOrders\RecordAiDiagnosesDTO;
use App\Application\Services\TactoTagResolver;
use App\Application\UseCases\Caravans\RegisterGestationDiagnosisUseCase;
use App\Core\Enums\FemaleReproductiveVerdict;
use App\Core\Enums\GestationStage;
use App\Core\Exceptions\DomainException;
use App\Core\Exceptions\EmptyWhileExposedException;
use App\Core\Exceptions\ServiceOrderDomainException;
use App\Core\Interfaces\ICaravanRepository;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Tacto verdicts dictated to an AI client ("la 1034 preñada, la 1040 vacía"), checked first.
 *
 * Every row runs through the same use case as the screen, inside one transaction. Checking
 * (`dryRun`) rolls it back: the user sees what recording would do (a verdict replaced, an empty
 * that stays provisional, a conception outside the service) before saying yes. Recording commits
 * only when every row passes: all or nothing. The tag alone tells the order when none was named.
 *
 * An empty may leave the service batch to the batch the user named; with the bulls still in, that
 * is the only way to record her (she ends her service there). A verdict already recorded that day is not recorded again, so a retried call adds no re-check.
 *
 * "El resto preñadas" (`restPregnant`) adds as pregnant every vientre of the order still sin tactar
 * that the dictation did not name: the order is the one named, or the only one the dictated tags
 * (or the open tactos) belong to. It is worked out again when recording, from what is pending then.
 */
final class RecordAiDiagnosesUseCase
{
    public const RECORDED = 'RECORDED';
    public const ALREADY_RECORDED = 'ALREADY_RECORDED';

    /** What the verdict does to the vientre. */
    public const EFFECT_NEW = 'NEW';
    public const EFFECT_REPLACES = 'REPLACES';
    public const EFFECT_RECHECK = 'RECHECK_PROVISIONAL';
    public const EFFECT_REPEATED = 'ALREADY_RECORDED';

    public const REJECTED = 'REJECTED';
    /** An empty still with the bulls: recorded only if she leaves the batch. */
    public const EMPTY_NEEDS_EXIT = 'EMPTY_NEEDS_EXIT';
    /** "El resto preñadas" over dictated tags of several orders, or several open tactos. */
    public const REST_NEEDS_ORDER = 'REST_NEEDS_ORDER';
    /** Months a tacto cannot tell (outside 0.5–9.5): asked back, never rounded into the range. */
    public const MONTHS_OUT_OF_RANGE = 'MONTHS_OUT_OF_RANGE';
    /** How a vientre covered by "el resto" was matched. */
    public const MATCH_REST = 'REST';

    public function __construct(
        private readonly TactoTagResolver $tags,
        private readonly ICaravanRepository $caravanRepository,
        private readonly RegisterGestationDiagnosisUseCase $registerDiagnosis,
        private readonly GetServiceOrderDiagnosisUseCase $getDiagnosis,
    ) {
    }

    /**
     * @return array{dry_run: bool, recorded: bool, diagnosis_date: string, results: list<array<string, mixed>>, problems: list<array<string, mixed>>, orders: list<array<string, mixed>>}
     *
     * @throws ServiceOrderDomainException
     */
    public function __invoke(RecordAiDiagnosesDTO $dto): array
    {
        $scope = $this->tags->scope($dto->companyId, $dto->serviceOrderId);
        ['resolved' => $resolved, 'problems' => $problems] = $this->tags->resolve($dto->diagnoses, $scope, $dto->dryRun);
        if ($dto->restPregnant) {
            [$rest, $restProblem] = $this->rest($dto, $scope['in_scope'], $resolved, $problems);
            array_push($resolved, ...$rest);
            if ($restProblem !== null) {
                $problems[] = $restProblem;
            }
        }

        // Recording takes only a list the user already confirmed: a tag in doubt stops it before any write.
        if (!$dto->dryRun && $problems !== []) {
            return $this->answer($dto, [], $problems, [], false);
        }

        DB::beginTransaction();
        try {
            $results = [];
            foreach ($resolved as $item) {
                $months = $item['row']['gestation_months'];
                if ($item['row']['is_pregnant'] && $months !== null && !GestationStage::monthsInRange($months)) {
                    $problems[] = [
                        'said' => $item['row']['tag'],
                        'kind' => self::MONTHS_OUT_OF_RANGE,
                        'message' => sprintf(
                            '%s: %s meses no es una gestación que mida el tacto (va de %s a %s). ¿Cuántos meses tiene?',
                            $item['candidate']['identification'],
                            str_replace('.', ',', (string) $months),
                            str_replace('.', ',', (string) GestationStage::MIN_MONTHS),
                            str_replace('.', ',', (string) GestationStage::MAX_MONTHS)
                        ),
                        'options' => [],
                    ];
                    continue;
                }
                try {
                    $results[] = DB::transaction(fn (): array => $this->recordOne($dto, $item));
                } catch (DomainException $e) {
                    $problems[] = [
                        'said' => $item['row']['tag'],
                        'kind' => $e instanceof EmptyWhileExposedException ? self::EMPTY_NEEDS_EXIT : self::REJECTED,
                        'message' => $e->getMessage(),
                        'options' => [],
                    ];
                }
            }

            [$results, $orders] = $this->withOutcome($results, $dto->companyId);
            $commit = !$dto->dryRun && $problems === [];
            $commit ? DB::commit() : DB::rollBack();
        } catch (Throwable $e) {
            DB::rollBack();
            throw $e;
        }

        // A failed recording reports only its problems: none of its rows was kept.
        return $this->answer($dto, $dto->dryRun || $commit ? $results : [], $problems, $orders, $commit);
    }

    /**
     * @param array{row: array{tag: string, is_pregnant: bool, gestation_stage: ?string, gestation_months: ?float, empty_destination_batch_id: ?int}, candidate: array<string, mixed>, match: string} $item
     * @return array<string, mixed>
     *
     * @throws DomainException
     */
    private function recordOne(RecordAiDiagnosesDTO $dto, array $item): array
    {
        $row = $item['row'];
        $candidate = $item['candidate'];
        $before = $candidate['female'];
        $verdict = $row['is_pregnant'] ? FemaleReproductiveVerdict::PREGNANT : FemaleReproductiveVerdict::EMPTY;

        $result = [
            'said' => $row['tag'],
            'match' => $item['match'],
            'caravan_id' => $candidate['caravan_id'],
            'identification' => $candidate['identification'],
            'order_id' => $candidate['order_id'],
            'order_code' => $candidate['order_code'],
            'batch_name' => $candidate['batch_name'],
            'verdict' => $verdict->value,
            'previous_verdict' => (string) $before['reproductive_status'],
            'previous_diagnosed_at' => $before['diagnosed_at'] ?? null,
            'outcome' => self::RECORDED,
            'effect' => $this->effectOf($before),
            'leaves' => !$row['is_pregnant'] && $row['empty_destination_batch_id'] !== null,
        ];

        if ($this->isAlreadyRecorded($before, $verdict, $dto->diagnosisDate, $candidate['caravan_id'], $row)) {
            return ['outcome' => self::ALREADY_RECORDED, 'effect' => self::EFFECT_REPEATED] + $result;
        }

        $recorded = ($this->registerDiagnosis)(new RegisterGestationDiagnosisDTO(
            caravanId: $candidate['caravan_id'],
            serviceOrderId: $candidate['order_id'],
            isPregnant: $row['is_pregnant'],
            gestationStage: $row['gestation_stage'],
            gestationMonths: $row['gestation_months'],
            diagnosisDate: $dto->diagnosisDate,
            emptyDestinationBatchId: $row['is_pregnant'] ? null : $row['empty_destination_batch_id'],
            userId: $dto->userId
        ), $dto->companyId);

        $warning = $recorded->conceptionWarning();

        return $warning !== null ? $result + ['conception_warning' => $warning['message']] : $result;
    }

    /**
     * Every vientre still sin tactar of the order "el resto" refers to, not named in the dictation
     * (nor offered as an option to a tag in doubt), as a pregnant row. Provisional empties are not
     * sin tactar: they are re-checked one by one.
     *
     * @param list<array<string, mixed>> $inScope
     * @param list<array{row: array<string, mixed>, candidate: array<string, mixed>, match: string}> $resolved
     * @param list<array<string, mixed>> $problems
     * @return array{0: list<array{row: array<string, mixed>, candidate: array<string, mixed>, match: string}>, 1: ?array<string, mixed>}
     */
    private function rest(RecordAiDiagnosesDTO $dto, array $inScope, array $resolved, array $problems): array
    {
        $orderIds = $dto->serviceOrderId !== null
            ? [$dto->serviceOrderId]
            : array_values(array_unique(array_map(static fn (array $i): int => (int) $i['candidate']['order_id'], $resolved)));
        if ($orderIds === []) {
            $orderIds = array_values(array_unique(array_map(static fn (array $c): int => (int) $c['order_id'], $inScope)));
        }

        if (count($orderIds) !== 1) {
            $codes = array_values(array_unique(array_map(
                static fn (array $c): string => $c['order_code'] . ' · ' . ($c['batch_name'] ?? 'sin lote'),
                array_filter($inScope, static fn (array $c): bool => in_array((int) $c['order_id'], $orderIds, true))
            )));

            return [[], [
                'said' => 'el resto',
                'kind' => self::REST_NEEDS_ORDER,
                'message' => '«El resto» puede ser de más de una orden (' . implode(', ', $codes) . '): ¿de qué lote?',
                'options' => [],
            ]];
        }

        $named = array_map(static fn (array $i): int => (int) $i['candidate']['caravan_id'], $resolved);
        $offered = array_map(static fn (array $o): string => (string) $o['identification'], array_merge(...array_column($problems, 'options')));

        $rest = [];
        foreach ($inScope as $candidate) {
            if ((int) $candidate['order_id'] !== $orderIds[0]
                || $candidate['female']['reproductive_status'] !== FemaleReproductiveVerdict::UNCHECKED->value
                // Not inseminated in an AI order: never served, so never swept in as pregnant.
                || ($candidate['female']['is_not_inseminated'] ?? false) === true
                || in_array((int) $candidate['caravan_id'], $named, true)
                || in_array($candidate['identification'], $offered, true)) {
                continue;
            }
            $rest[] = [
                'row' => [
                    'tag' => $candidate['identification'],
                    'is_pregnant' => true,
                    'gestation_stage' => null,
                    'gestation_months' => null,
                    'empty_destination_batch_id' => null,
                ],
                'candidate' => $candidate,
                'match' => self::MATCH_REST,
            ];
        }

        return [$rest, null];
    }

    /** @param array<string, mixed> $before */
    private function effectOf(array $before): string
    {
        if (($before['is_provisional_empty'] ?? false) === true) {
            return self::EFFECT_RECHECK;
        }

        return $before['reproductive_status'] === FemaleReproductiveVerdict::UNCHECKED->value
            ? self::EFFECT_NEW
            : self::EFFECT_REPLACES;
    }

    /**
     * Each row with how the vientre is left (gestation, provisional empty), and every order
     * touched with its progress: read inside the transaction, so a check sees it too.
     *
     * @param list<array<string, mixed>> $results
     * @return array{0: list<array<string, mixed>>, 1: list<array<string, mixed>>}
     *
     * @throws ServiceOrderDomainException
     */
    private function withOutcome(array $results, int $companyId): array
    {
        $details = [];
        foreach (array_unique(array_column($results, 'order_id')) as $orderId) {
            $details[(int) $orderId] = ($this->getDiagnosis)((int) $orderId, $companyId);
        }

        $results = array_map(static function (array $result) use ($details): array {
            $female = [];
            foreach ($details[$result['order_id']]['females'] as $candidate) {
                if ((int) $candidate['female_caravan_id'] === $result['caravan_id']) {
                    $female = $candidate;
                    break;
                }
            }

            return $result + [
                'gestation_stage' => $female['gestation_stage'] ?? null,
                'gestation_months' => $female['gestation_months'] ?? null,
                'is_provisional_empty' => (bool) ($female['is_provisional_empty'] ?? false),
                'current_batch_name' => $female['current_batch_name'] ?? null,
                'is_empty_to_confirm' => (bool) ($female['is_empty_to_confirm'] ?? false),
                'empty_confirm_from' => $female['empty_confirm_from'] ?? null,
            ];
        }, $results);

        $orders = array_values(array_map(static function (array $detail) use ($results): array {
            $rows = array_values(array_filter($results, static fn (array $r): bool => $r['order_id'] === $detail['order_id']));

            return [
                'order_id' => $detail['order_id'],
                'code' => $detail['code'],
                'batch_name' => $detail['batch_name'],
                'status' => $detail['status'],
                'dictated' => count($rows),
                'rest' => count(array_filter($rows, static fn (array $r): bool => $r['match'] === self::MATCH_REST)),
                'pregnant' => count(array_filter($rows, static fn (array $r): bool => $r['verdict'] === FemaleReproductiveVerdict::PREGNANT->value)),
                'empty' => count(array_filter($rows, static fn (array $r): bool => $r['verdict'] === FemaleReproductiveVerdict::EMPTY->value)),
                'summary' => $detail['summary'],
                'pending_if_closed_today' => $detail['pending_if_closed_today'],
                'ai_close_blocker' => $detail['ai_close_blocker'],
            ];
        }, $details));

        return [$results, $orders];
    }

    /**
     * @param list<array<string, mixed>> $results
     * @param list<array<string, mixed>> $problems
     * @param list<array<string, mixed>> $orders
     * @return array{dry_run: bool, recorded: bool, diagnosis_date: string, results: list<array<string, mixed>>, problems: list<array<string, mixed>>, orders: list<array<string, mixed>>}
     */
    private function answer(RecordAiDiagnosesDTO $dto, array $results, array $problems, array $orders, bool $recorded): array
    {
        return [
            'dry_run' => $dto->dryRun,
            'recorded' => $recorded,
            'diagnosis_date' => $dto->diagnosisDate,
            'results' => $results,
            'problems' => $problems,
            'orders' => $recorded || $dto->dryRun ? $orders : [],
        ];
    }

    /**
     * The same verdict on the same day, with nothing new about the gestation, is a repeat.
     *
     * @param array<string, mixed> $before
     * @param array{gestation_stage: ?string, gestation_months: ?float} $row
     */
    private function isAlreadyRecorded(array $before, FemaleReproductiveVerdict $verdict, string $date, int $caravanId, array $row): bool
    {
        if ($before['reproductive_status'] !== $verdict->value || ($before['diagnosed_at'] ?? null) !== $date) {
            return false;
        }

        if ($verdict === FemaleReproductiveVerdict::EMPTY || ($row['gestation_months'] === null && $row['gestation_stage'] === null)) {
            return true;
        }

        $gestation = $this->caravanRepository->findById($caravanId)?->getActiveGestation();
        if ($gestation === null) {
            return false;
        }

        if ($row['gestation_months'] !== null) {
            return $gestation->getGestationMonths() !== null
                && abs($gestation->getGestationMonths() - $row['gestation_months']) < 0.001;
        }

        return $gestation->getGestationStage() === GestationStage::from((string) $row['gestation_stage']);
    }
}

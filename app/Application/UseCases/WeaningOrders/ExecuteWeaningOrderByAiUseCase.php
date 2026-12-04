<?php

declare(strict_types=1);

namespace App\Application\UseCases\WeaningOrders;

use App\Application\DTOs\WeaningOrders\ExecuteWeaningOrderByAiDTO;
use App\Application\DTOs\WeaningOrders\WeaningExecutionDeclarationDTO;
use App\Application\DTOs\WeaningOrders\WeaningFieldData;
use App\Application\Services\WeaningAiSupport;
use App\Core\Entities\WeaningOrderAnimalEntity;
use App\Core\Entities\WeaningOrderEntity;
use App\Core\Enums\TransferOrderCategoryMode;
use App\Core\Exceptions\DomainException;
use App\Core\Interfaces\IWeaningOrderRepository;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Calves of an open weaning order weaned as dictated to an AI client ("de la 0001 destetamos todas
 * menos la 52"), checked first.
 *
 * The order is told by its code as said (the number alone when it names one open order); its
 * calves by their tag among the ones it still has pending. Where they go and the category they take
 * are the order's: only an order that left the category for the chute asks it for every calf ("¿o
 * queda como está?"). Then the same use case as "Ejecutar orden" weans them, so its rules and the
 * deviations it records are the same. Checking (`dryRun`) runs it inside a transaction that is
 * rolled back.
 */
final class ExecuteWeaningOrderByAiUseCase
{
    public const ORDER_NOT_FOUND = 'ORDER_NOT_FOUND';
    public const ORDER_AMBIGUOUS = 'ORDER_AMBIGUOUS';
    public const ORDER_NOT_OPEN = 'ORDER_NOT_OPEN';
    public const CATEGORY_MISSING = 'CATEGORY_MISSING';
    public const NOTHING_TO_WEAN = 'NOTHING_TO_WEAN';
    /** Said for a calf whose category stays as it is, on an order that decides it at the chute. */
    public const KEEP = 'KEEP';

    public function __construct(
        private readonly WeaningAiSupport $support,
        private readonly IWeaningOrderRepository $orders,
        private readonly ExecuteWeaningOrderUseCase $execute,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function __invoke(ExecuteWeaningOrderByAiDTO $dto): array
    {
        ['order' => $order, 'problem' => $orderProblem] = $this->order($dto);

        if ($order === null) {
            return $this->answer($dto, null, [], [], null, [], [$orderProblem], false);
        }

        ['resolved' => $resolved, 'problems' => $problems, 'left_out' => $leftOut] = $this->resolve($dto, $order);

        if ((!$dto->dryRun && $problems !== []) || $resolved === []) {
            if ($resolved === [] && $problems === []) {
                $problems[] = WeaningAiSupport::problem(null, self::NOTHING_TO_WEAN, "No queda ninguna cría para destetar con la orden {$order->getCode()}.");
            }

            return $this->answer($dto, $order, $dto->dryRun ? $resolved : [], $leftOut, null, [], $problems, false);
        }

        $saidByTag = [];
        foreach ($resolved as $item) {
            $saidByTag[strtoupper((string) $item['line']->getIdentification())] = $item['said'];
        }
        $caravanIds = array_map(static fn (array $item): int => $item['line']->getCaravanId(), $resolved);
        $pending = array_map(static fn (WeaningOrderAnimalEntity $a): int => $a->getCaravanId(), $order->pendingAnimals());
        $onlyIds = count($caravanIds) === count($pending) ? null : $caravanIds;

        $warnings = [];
        $summary = null;
        DB::beginTransaction();
        try {
            try {
                $result = ($this->execute)(
                    (int) $order->getId(),
                    $dto->companyId,
                    $dto->userId,
                    $dto->weaningDate,
                    $this->fieldData($resolved, $dto->notWeighedRest),
                    $onlyIds,
                    $dto->weaningType !== null ? WeaningExecutionDeclarationDTO::fromArray(['weaning_type' => $dto->weaningType]) : null,
                    weighingIncident: $dto->weighingIncident
                );
                $warnings = $result['warnings'] ?? [];
            } catch (DomainException $e) {
                $problems = [...$problems, ...WeaningAiSupport::refusal($e, $saidByTag)];
            }

            $commit = !$dto->dryRun && $problems === [];
            $after = $problems === [] ? $this->orders->findById((int) $order->getId(), $dto->companyId) : null;
            if ($after !== null) {
                $summary = [
                    ...WeaningAiSupport::orderSummary($after, true, $caravanIds),
                    'status' => $after->getStatus()->label(),
                    'pending_after' => $after->pendingCount(),
                ];
            }
            $commit ? DB::commit() : DB::rollBack();
        } catch (Throwable $e) {
            DB::rollBack();
            throw $e;
        }

        return $this->answer($dto, $order, $dto->dryRun || $commit ? $resolved : [], $leftOut, $summary, $warnings, $problems, $commit);
    }

    /**
     * The order the user named: its exact code, or the one open order whose code ends with the
     * number said ("la 0001", "la 3").
     *
     * @return array{order: ?WeaningOrderEntity, problem: ?array<string, mixed>}
     */
    private function order(ExecuteWeaningOrderByAiDTO $dto): array
    {
        $said = trim($dto->order);
        $exact = $this->orders->findByCode(strtoupper($said), $dto->companyId);

        $open = array_values(array_filter(
            $this->orders->list($dto->companyId),
            static fn (WeaningOrderEntity $o): bool => $o->getStatus()->isOpen()
        ));
        $codes = implode(', ', array_map(static fn (WeaningOrderEntity $o): string => $o->getCode(), $open));

        if ($exact === null) {
            $digits = ltrim((string) preg_replace('/\D/', '', $said), '0');
            $byNumber = $digits === '' ? [] : array_values(array_filter(
                $open,
                static fn (WeaningOrderEntity $o): bool => ltrim((string) preg_replace('/\D/', '', substr($o->getCode(), -4)), '0') === $digits
            ));

            if (count($byNumber) > 1) {
                return ['order' => null, 'problem' => WeaningAiSupport::problem($said, self::ORDER_AMBIGUOUS, sprintf(
                    '«%s» coincide con varias órdenes de destete abiertas: %s. ¿Cuál es?',
                    $said,
                    implode(', ', array_map(static fn (WeaningOrderEntity $o): string => $o->getCode(), $byNumber))
                ))];
            }

            // The list does not carry each calf: the order is read whole.
            $exact = isset($byNumber[0]) ? $this->orders->findById((int) $byNumber[0]->getId(), $dto->companyId) : null;
        }

        if ($exact === null) {
            return ['order' => null, 'problem' => WeaningAiSupport::problem($said, self::ORDER_NOT_FOUND, "No encontré la orden de destete «{$said}»."
                . ($codes !== '' ? " Abiertas: {$codes}." : ' No hay órdenes de destete abiertas.'))];
        }

        if (!$exact->getStatus()->isOpen()) {
            return ['order' => null, 'problem' => WeaningAiSupport::problem($said, self::ORDER_NOT_OPEN, $exact->getStatus()->isEditable()
                ? "La orden {$exact->getCode()} es un borrador: se emite desde la pantalla antes de destetar con ella."
                : "La orden {$exact->getCode()} está {$exact->getStatus()->label()}: no admite más destetes.")];
        }

        return ['order' => $exact, 'problem' => null];
    }

    /**
     * The calves to wean: every pending one but the ones left out, or only the ones named; and what
     * was said of each.
     *
     * @return array{resolved: list<array{said: string, line: WeaningOrderAnimalEntity, match: string, row: ?array<string, mixed>, category: ?array{0: int, 1: ?int}, category_name: ?string, keeps: bool}>, problems: list<array<string, mixed>>, left_out: list<array{said: string, identification: string}>}
     */
    private function resolve(ExecuteWeaningOrderByAiDTO $dto, WeaningOrderEntity $order): array
    {
        $lines = [];
        foreach ($order->pendingAnimals() as $line) {
            if ($line->getIdentification() !== null) {
                $lines[] = ['identification' => (string) $line->getIdentification(), 'batch_name' => $line->getSourceBatchName(), 'line' => $line];
            }
        }
        $notPending = "no es una cría pendiente de la orden {$order->getCode()}.";
        $problems = [];

        // What was said of each calf, by caravan id.
        $rows = [];
        foreach ($dto->calves as $row) {
            $found = $this->support->matchCalf($row['tag'], $lines, $dto->dryRun, "«{$row['tag']}» {$notPending}", $dto->companyId);
            if ($found['problem'] !== null) {
                $problems[] = $found['problem'];
                continue;
            }
            $id = $found['candidate']['line']->getCaravanId();
            if (isset($rows[$id])) {
                $problems[] = WeaningAiSupport::problem($row['tag'], WeaningAiSupport::DUPLICATE, "{$found['candidate']['identification']} aparece dos veces.");
                continue;
            }
            $rows[$id] = ['row' => $row, 'match' => (string) $found['match']];
        }

        $left = [];
        foreach ($dto->except as $tag) {
            $found = $this->support->matchCalf($tag, $lines, $dto->dryRun, "«{$tag}» {$notPending}", $dto->companyId);
            if ($found['problem'] !== null) {
                $problems[] = $found['problem'];
                continue;
            }
            $left[$found['candidate']['line']->getCaravanId()] = ['said' => $tag, 'identification' => $found['candidate']['identification']];
        }

        $chosen = $dto->all
            ? array_values(array_filter($lines, static fn (array $l): bool => !isset($left[$l['line']->getCaravanId()])))
            : array_values(array_filter($lines, static fn (array $l): bool => isset($rows[$l['line']->getCaravanId()])));

        $atChute = $order->getCategoryMode() === TransferOrderCategoryMode::AT_CHUTE;
        $resolved = [];
        foreach ($chosen as $candidate) {
            $line = $candidate['line'];
            $said = $rows[$line->getCaravanId()]['row'] ?? null;
            $text = $said['category'] ?? null;
            // "El resto queda como está": a calf said nothing of keeps its category.
            $keeps = ($text !== null && strtoupper($text) === self::KEEP) || ($text === null && $dto->keepRest);
            $category = null;
            $categoryName = null;

            if ($text !== null && !$keeps) {
                $picked = $this->support->categoryFor((string) $line->getIdentification(), $text, $line->getSex(), $line->isCastrated());
                if ($picked['problem'] !== null) {
                    $problems[] = [...$picked['problem'], 'said' => $said['tag']];
                    continue;
                }
                $category = $picked['pair'];
                $categoryName = $picked['name'];
            } elseif ($atChute && !$keeps) {
                $problems[] = WeaningAiSupport::problem(
                    $said['tag'] ?? (string) $line->getIdentification(),
                    self::CATEGORY_MISSING,
                    "La orden {$order->getCode()} deja la categoría para la manga: ¿qué categoría toma {$line->getIdentification()}, o queda como está?"
                );
            }

            $resolved[] = [
                'said' => $said['tag'] ?? (string) $line->getIdentification(),
                'line' => $line,
                'match' => $rows[$line->getCaravanId()]['match'] ?? 'ORDER',
                'row' => $said,
                'category' => $category,
                'category_name' => $categoryName,
                'keeps' => $keeps,
            ];
        }

        return ['resolved' => $resolved, 'problems' => $problems, 'left_out' => array_values($left)];
    }

    /**
     * @param list<array<string, mixed>> $resolved
     * @return array<int, WeaningFieldData>
     */
    private function fieldData(array $resolved, bool $notWeighedRest): array
    {
        $byCaravan = [];
        foreach ($resolved as $item) {
            $byCaravan[$item['line']->getCaravanId()] = new WeaningFieldData(
                weightKg: $item['row']['weight'] ?? null,
                observations: $item['row']['notes'] ?? null,
                categoryId: $item['category'][0] ?? null,
                subcategoryId: $item['category'][1] ?? null,
                notWeighed: $notWeighedRest && ($item['row']['weight'] ?? null) === null,
            );
        }

        return $byCaravan;
    }

    /**
     * @param list<array<string, mixed>> $resolved
     * @param list<array{said: string, identification: string}> $leftOut
     * @param list<array<string, mixed>> $warnings
     * @param list<array<string, mixed>> $problems
     * @return array<string, mixed>
     */
    private function answer(
        ExecuteWeaningOrderByAiDTO $dto,
        ?WeaningOrderEntity $order,
        array $resolved,
        array $leftOut,
        ?array $summary,
        array $warnings,
        array $problems,
        bool $recorded
    ): array {
        $destinationOf = [];
        foreach ($order?->getDestinations() ?? [] as $d) {
            $destinationOf[$d->getKey()] = $d->staysInPlace()
                ? 'Quedan en su lote'
                : (string) ($d->getResolvedBatchName() ?? $d->getTargetBatchName() ?? $d->getNewBatchName() ?? $d->getLabel());
        }

        return [
            'dry_run' => $dto->dryRun,
            'recorded' => $recorded,
            'weaning_date' => $dto->weaningDate,
            'weaning_type' => $dto->weaningType,
            'order' => $order === null ? null : [
                'id' => $order->getId(),
                'code' => $order->getCode(),
                'category_mode' => $order->getCategoryMode()->value,
                'category_mode_label' => $order->getCategoryMode()->label(),
                'planned_weaning_type' => $order->getWeaningType()?->value,
                'pending_before' => $order->pendingCount(),
            ],
            'outcome' => $summary,
            'results' => array_map(fn (array $item): array => [
                'said' => $item['said'],
                'match' => $item['match'],
                'caravan_id' => $item['line']->getCaravanId(),
                'identification' => $item['line']->getIdentification(),
                'sex' => $item['line']->getSex(),
                'from_batch_name' => $item['line']->getSourceBatchName(),
                'destination' => $destinationOf[(string) $item['line']->getDestinationKey()] ?? null,
                'category_name' => $item['line']->getCurrentCategoryLabel(),
                'new_category_name' => $item['category_name']
                    ?? ($item['keeps'] ? null : ($item['line']->hasTargetCategory() ? $item['line']->getTargetCategoryLabel() : null)),
                'weight' => $item['row']['weight'] ?? null,
                'not_weighed' => $dto->notWeighedRest && ($item['row']['weight'] ?? null) === null,
                'notes' => $item['row']['notes'] ?? null,
            ], $resolved),
            // The calves said as left out, with their full tag: they stay pending in the order.
            'left_out' => $leftOut,
            'warnings' => array_values($warnings),
            'problems' => $problems,
        ];
    }
}

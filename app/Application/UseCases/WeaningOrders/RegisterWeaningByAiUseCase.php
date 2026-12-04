<?php

declare(strict_types=1);

namespace App\Application\UseCases\WeaningOrders;

use App\Application\DTOs\WeaningOrders\EmitWeaningOrderDTO;
use App\Application\DTOs\WeaningOrders\RegisterWeaningByAiDTO;
use App\Application\DTOs\WeaningOrders\WeaningFieldData;
use App\Application\Services\WeaningAiSupport;
use App\Core\Entities\WeaningOrderEntity;
use App\Core\Exceptions\DomainException;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * A weaning that already happened, dictated to an AI client and checked first.
 *
 * Each calf is told by its tag as the user said it among the calves at foot; a calf held by an open
 * weaning order is weaned with that order (ExecuteWeaningOrderByAiUseCase), never with a new one.
 * The category is the one the user named, or the calf keeps its own. Then the weaning runs through
 * the same use case as the screen ("Registrar destete"): the same rules, the same split into one
 * order per activity. Checking (`dryRun`) runs all of it inside a transaction that is rolled back,
 * so it answers what registering would do, including every refusal of those rules.
 */
final class RegisterWeaningByAiUseCase
{
    public const IN_OPEN_ORDER = 'IN_OPEN_ORDER';

    public function __construct(
        private readonly WeaningAiSupport $support,
        private readonly RegisterWeaningUseCase $register,
    ) {
    }

    /**
     * @return array{dry_run: bool, recorded: bool, weaning_date: string, orders: list<array<string, mixed>>, results: list<array<string, mixed>>, warnings: list<array<string, mixed>>, problems: list<array<string, mixed>>}
     */
    public function __invoke(RegisterWeaningByAiDTO $dto): array
    {
        ['resolved' => $resolved, 'problems' => $problems] = $this->resolve($dto);

        if ((!$dto->dryRun && $problems !== []) || $resolved === []) {
            return $this->answer($dto, $dto->dryRun ? $resolved : [], [], [], $problems, false);
        }

        $saidByTag = [];
        foreach ($resolved as $item) {
            $saidByTag[strtoupper($item['calf']['identification'])] = $item['row']['tag'];
        }

        $orders = [];
        $warnings = [];
        DB::beginTransaction();
        try {
            try {
                $result = ($this->register)($this->emit($dto, $resolved), $this->fieldData($resolved, $dto->notWeighedRest), $dto->weighingIncident);
                $orders = $result['orders'];
                $warnings = $result['warnings'];
            } catch (DomainException $e) {
                $problems = [...$problems, ...WeaningAiSupport::refusal($e, $saidByTag)];
            }

            $commit = !$dto->dryRun && $problems === [];
            // Read before rolling back: a check tells the orders it would create.
            $summaries = array_map(static fn (WeaningOrderEntity $o): array => WeaningAiSupport::orderSummary($o, $commit), $orders);
            $commit ? DB::commit() : DB::rollBack();
        } catch (Throwable $e) {
            DB::rollBack();
            throw $e;
        }

        return $this->answer($dto, $dto->dryRun || $commit ? $resolved : [], $summaries, $warnings, $problems, $commit);
    }

    /**
     * @return array{resolved: list<array{row: array<string, mixed>, calf: array<string, mixed>, match: string, category: ?array{0: int, 1: ?int}, category_name: ?string}>, problems: list<array<string, mixed>>}
     */
    private function resolve(RegisterWeaningByAiDTO $dto): array
    {
        $calves = $this->support->calvesAtFoot();
        $resolved = [];
        $problems = [];
        $seen = [];

        foreach ($dto->calves as $row) {
            $said = $row['tag'];
            $found = $this->support->matchCalf($said, $calves, $dto->dryRun, "«{$said}» no es una cría al pie con caravana.", $dto->companyId);

            if ($found['problem'] !== null) {
                $problems[] = $found['problem'];
                continue;
            }

            $calf = $found['candidate'];
            if (isset($seen[$calf['caravan_id']])) {
                $problems[] = WeaningAiSupport::problem($said, WeaningAiSupport::DUPLICATE, "{$calf['identification']} aparece dos veces.");
                continue;
            }
            $seen[$calf['caravan_id']] = true;

            if ($calf['open_order_code'] !== null) {
                $problems[] = WeaningAiSupport::problem(
                    $said,
                    self::IN_OPEN_ORDER,
                    "{$calf['identification']} está en la orden de destete {$calf['open_order_code']}, abierta: se desteta con esa orden (destetar_orden), no con un destete nuevo."
                );
                continue;
            }

            $category = null;
            $categoryName = null;
            if ($row['category'] !== null) {
                $chosen = $this->support->categoryFor($calf['identification'], $row['category'], $calf['sex'], $calf['is_castrated']);
                if ($chosen['problem'] !== null) {
                    $problems[] = [...$chosen['problem'], 'said' => $said];
                    continue;
                }
                $category = $chosen['pair'];
                $categoryName = $chosen['name'];
            }

            $resolved[] = ['row' => $row, 'calf' => $calf, 'match' => (string) $found['match'], 'category' => $category, 'category_name' => $categoryName];
        }

        return ['resolved' => $resolved, 'problems' => $problems];
    }

    /** @param list<array<string, mixed>> $resolved */
    private function emit(RegisterWeaningByAiDTO $dto, array $resolved): EmitWeaningOrderDTO
    {
        $single = count($dto->destinations) === 1;
        $onlyKey = $single ? $dto->destinations[0]['key'] : null;
        $declares = array_filter($resolved, static fn (array $item): bool => $item['category'] !== null) !== [];

        return EmitWeaningOrderDTO::fromArray([
            'destination_mode' => $single ? 'single' : 'per_animal',
            'category_mode' => $declares ? 'DECLARED' : 'KEEP',
            'weaning_date' => $dto->weaningDate,
            'weaning_type' => $dto->weaningType,
            'issue' => true,
            'destinations' => array_map(static fn (array $d): array => [...$d, 'label' => ''], $dto->destinations),
            'animals' => array_map(static fn (array $item): array => [
                'caravan_id' => $item['calf']['caravan_id'],
                'destination_key' => $onlyKey ?? $item['row']['destination_key'],
                'target_category_id' => $item['category'][0] ?? null,
                'target_subcategory_id' => $item['category'][1] ?? null,
            ], $resolved),
        ], $dto->companyId, $dto->userId);
    }

    /**
     * @param list<array<string, mixed>> $resolved
     * @return array<int, WeaningFieldData>
     */
    private function fieldData(array $resolved, bool $notWeighedRest): array
    {
        $byCaravan = [];
        foreach ($resolved as $item) {
            $byCaravan[(int) $item['calf']['caravan_id']] = new WeaningFieldData(
                weightKg: $item['row']['weight'],
                observations: $item['row']['notes'],
                notWeighed: $notWeighedRest && $item['row']['weight'] === null,
            );
        }

        return $byCaravan;
    }

    /**
     * @param list<array<string, mixed>> $resolved
     * @param list<array<string, mixed>> $orders
     * @param list<array<string, mixed>> $warnings
     * @param list<array<string, mixed>> $problems
     * @return array{dry_run: bool, recorded: bool, weaning_date: string, orders: list<array<string, mixed>>, results: list<array<string, mixed>>, warnings: list<array<string, mixed>>, problems: list<array<string, mixed>>}
     */
    private function answer(RegisterWeaningByAiDTO $dto, array $resolved, array $orders, array $warnings, array $problems, bool $recorded): array
    {
        return [
            'dry_run' => $dto->dryRun,
            'recorded' => $recorded,
            'weaning_date' => $dto->weaningDate,
            'weaning_type' => $dto->weaningType,
            'orders' => $orders,
            'results' => array_map(fn (array $item): array => [
                'said' => $item['row']['tag'],
                'match' => $item['match'],
                'caravan_id' => (int) $item['calf']['caravan_id'],
                'identification' => $item['calf']['identification'],
                'sex' => $item['calf']['sex'],
                'is_castrated' => $item['calf']['is_castrated'],
                'mother_identification' => $item['calf']['mother_identification'],
                'from_batch_name' => $item['calf']['batch_name'],
                'destination_key' => count($dto->destinations) === 1 ? $dto->destinations[0]['key'] : $item['row']['destination_key'],
                'category_name' => $this->support->pairName($item['calf']['category_id'], $item['calf']['subcategory_id']),
                'new_category_name' => $item['category_name'],
                'weight' => $item['row']['weight'],
                'not_weighed' => $dto->notWeighedRest && $item['row']['weight'] === null,
                'notes' => $item['row']['notes'],
            ], $resolved),
            'warnings' => array_values($warnings),
            'problems' => $problems,
        ];
    }
}

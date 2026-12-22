<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Core\Enums\CategoryChangeSource;
use App\Core\Enums\TransferOrderCategoryMode;
use App\Core\Enums\TransferOrderStatus;
use App\Core\Enums\WeighingTypeCode;
use App\Core\Interfaces\IActivityMovementReader;
use App\Core\Services\AnimalCategoryTextResolver;
use App\Core\ValueObjects\ActivityMovementCriteria;
use App\Core\ValueObjects\AnimalLabel;
use App\Infrastructure\Persistence\Support\BatchActivityAt;
use App\Infrastructure\Persistence\Support\StageChangeRows;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * One query over the batch-to-batch movements, one over the batches that became Cría as a whole, plus lookups (category changes and weights) by
 * id, so the cost does not grow with one query per row. Every join is pinned to the company.
 *
 * How the category of a row is known (`category_basis`):
 * - RECORDED: the movement left a change in the category history (transfers since C3).
 * - DECLARED: no change on record, but the order line declares the category it moved to; the one
 *   it had before is not known.
 * - UNCHANGED: the order kept the category, or the movement has no order and is a transfer
 *   (manual relocation, bulls to service). The category is the one the history says it had then.
 * - NOT_RECORDED: the category may have changed without leaving a change (a weaning without
 *   order, a transfer that changed it at the chute before C3). Only the category after is given.
 */
class EloquentActivityMovementReader implements IActivityMovementReader
{
    /** Written by the transfer into the movement note when it changes the category. */
    private const CATEGORY_NOTE_MARK = ' Categoría: ';

    private const BATCH_AVERAGE_TYPES = [WeighingTypeCode::BATCH_AVERAGE->value, WeighingTypeCode::BATCH_CONTROL->value];

    /** @var array<int, string>|null The category catalog, loaded once when an order declares one. */
    private ?array $categoryNames = null;

    /** @var array<int, string> */
    private array $subcategoryNames = [];

    public function movements(ActivityMovementCriteria $criteria): array
    {
        $rows = $criteria->kind === ActivityMovementCriteria::KIND_STAGE_CHANGE ? collect() : $this->query($criteria)->get();
        if ($criteria->kind === null || $criteria->kind === ActivityMovementCriteria::KIND_STAGE_CHANGE) {
            $stageChanges = StageChangeRows::for($criteria);
            // Stable: within a day each kind keeps its own order.
            $rows = $stageChanges->isEmpty() ? $rows : $rows->concat($stageChanges)->sortByDesc(fn (object $row) => substr((string) $row->movement_date, 0, 10))->values();
        }
        if ($rows->isEmpty()) {
            return [];
        }

        $changes = $this->categoryChanges($rows->pluck('linked_change_id')->merge($rows->pluck('next_change_id'))->filter()->unique()->all());
        $weights = $this->weights($rows->pluck('weight_id')->filter()->unique()->all());
        $currentCategories = $this->currentCategories($rows->pluck('caravan_id')->unique()->all());

        return $rows
            ->map(fn (object $row) => $this->row($row, $changes, $weights, $currentCategories))
            ->filter(fn (array $row) => $this->matchesAfterBuild($row, $criteria))
            ->values()
            ->all();
    }

    private function query(ActivityMovementCriteria $criteria): Builder
    {
        $company = $criteria->companyId;
        $day = 'DATE(m.movement_date)';
        // The activity each batch had that day, not today's.
        $fromActivity = BatchActivityAt::sql('fb', 'm.movement_date', 'm.id');
        $toActivity = BatchActivityAt::sql('tb', 'm.movement_date', 'm.id');

        return DB::table('caravan_movements as m')
            ->join('caravans as c', 'c.id', '=', 'm.caravan_id')
            ->join('batches as fb', fn ($join) => $join->on('fb.id', '=', 'm.from_batch_id')->where('fb.company_id', $company))
            ->join('batches as tb', fn ($join) => $join->on('tb.id', '=', 'm.to_batch_id')->where('tb.company_id', $company))
            ->leftJoin('activities as fa', 'fa.id', '=', DB::raw($fromActivity))
            ->leftJoin('activities as ta', 'ta.id', '=', DB::raw($toActivity))
            ->leftJoin('caravan_lineage as lin', 'lin.caravan_id', '=', 'c.id')
            ->leftJoin('caravans as mo', 'mo.id', '=', 'lin.mother_id')
            ->leftJoin('transfer_order_animals as tl', fn ($join) => $join->on('tl.caravan_movement_id', '=', 'm.id')->where('tl.company_id', $company))
            ->leftJoin('transfer_orders as tor', fn ($join) => $join->on('tor.id', '=', 'tl.transfer_order_id')->where('tor.company_id', $company))
            ->leftJoin('weaning_order_animals as wl', fn ($join) => $join->on('wl.caravan_movement_id', '=', 'm.id')->where('wl.company_id', $company))
            ->leftJoin('weaning_orders as wor', fn ($join) => $join->on('wor.id', '=', 'wl.weaning_order_id')->where('wor.company_id', $company))
            ->where('m.company_id', $company)
            ->whereIn('m.type', [ActivityMovementCriteria::KIND_TRANSFER, ActivityMovementCriteria::KIND_WEANING])
            ->whereColumn('m.from_batch_id', '<>', 'm.to_batch_id')
            // A transfer that was undone did not happen (the movement back is not a TRANSFER either).
            ->where(fn (Builder $q) => $q->whereNull('tor.status')->orWhere('tor.status', '<>', TransferOrderStatus::CANCELLED->value))
            ->when($criteria->from !== null, fn (Builder $q) => $q->whereRaw("{$day} >= ?", [$criteria->from]))
            ->when($criteria->to !== null, fn (Builder $q) => $q->whereRaw("{$day} <= ?", [$criteria->to]))
            ->when($criteria->fromActivityId !== null, fn (Builder $q) => $q->whereRaw("{$fromActivity} = ?", [$criteria->fromActivityId]))
            ->when($criteria->toActivityId !== null, fn (Builder $q) => $q->whereRaw("{$toActivity} = ?", [$criteria->toActivityId]))
            ->when($criteria->batchId !== null, fn (Builder $q) => $q->where(
                fn (Builder $side) => $side->where('m.from_batch_id', $criteria->batchId)->orWhere('m.to_batch_id', $criteria->batchId)
            ))
            ->when($criteria->sex !== null, fn (Builder $q) => $q->where('c.sex', $criteria->sex))
            ->when($criteria->kind !== null, fn (Builder $q) => $q->where('m.type', $criteria->kind))
            ->when($criteria->caravanId !== null, fn (Builder $q) => $q->where('m.caravan_id', $criteria->caravanId))
            ->when($criteria->orderCode !== null, fn (Builder $q) => $q->where(
                fn (Builder $code) => $code->where('tor.code', $criteria->orderCode)->orWhere('wor.code', $criteria->orderCode)
            ))
            ->orderByDesc('m.movement_date')->orderByDesc('m.id')
            ->select([
                'm.id', 'm.type', 'm.movement_date', 'm.caravan_id', 'm.observations',
                'c.identification', 'c.sex', 'mo.identification as mother_identification',
                'fb.id as from_batch_id', 'fb.name as from_batch_name', 'fa.id as from_activity_id', 'fa.name as from_activity_name',
                'tb.id as to_batch_id', 'tb.name as to_batch_name', 'ta.id as to_activity_id', 'ta.name as to_activity_name',
                'tor.id as transfer_order_id', 'tor.code as transfer_order_code', 'tor.category_mode as transfer_category_mode',
                'tl.target_category_id as transfer_target_category_id', 'tl.target_subcategory_id as transfer_target_subcategory_id',
                'wor.id as weaning_order_id', 'wor.code as weaning_order_code', 'wor.category_mode as weaning_category_mode',
                'wl.target_category_id as weaning_target_category_id', 'wl.target_subcategory_id as weaning_target_subcategory_id',
            ])
            // The change the movement left in the history: same animal, same day, from a transfer or
            // a weaning, pointing at the same order (or at none when the movement had none).
            ->selectSub(fn (Builder $sub) => $sub->from('caravan_category_changes as cc')
                ->select('cc.id')
                ->whereColumn('cc.caravan_id', 'm.caravan_id')
                ->whereColumn('cc.company_id', 'm.company_id')
                ->whereRaw("DATE(cc.occurred_on) = {$day}")
                ->where(fn (Builder $source) => $source
                    ->where(fn (Builder $transfer) => $transfer
                        ->where('m.type', ActivityMovementCriteria::KIND_TRANSFER)
                        ->where('cc.source_type', CategoryChangeSource::TRANSFER_ORDER->value)
                        ->where(fn (Builder $order) => $order->whereColumn('cc.source_id', 'tl.transfer_order_id')
                            ->orWhere(fn (Builder $none) => $none->whereNull('cc.source_id')->whereNull('tl.transfer_order_id'))))
                    ->orWhere(fn (Builder $weaning) => $weaning
                        ->where('m.type', ActivityMovementCriteria::KIND_WEANING)
                        ->where('cc.source_type', CategoryChangeSource::WEANING->value)
                        ->where(fn (Builder $order) => $order->whereColumn('cc.source_id', 'wl.weaning_order_id')
                            ->orWhere(fn (Builder $none) => $none->whereNull('cc.source_id')->whereNull('wl.weaning_order_id')))))
                ->orderByDesc('cc.id')
                ->limit(1), 'linked_change_id')
            // The first change after the movement: the category it had until then is its "from".
            ->selectSub(StageChangeRows::nextChange('m.caravan_id', $day), 'next_change_id')
            // The weight of the day, or the last one known before it.
            ->selectSub(StageChangeRows::weightAt('m.caravan_id', $day), 'weight_id');
    }

    /**
     * @param array<int, int> $ids
     * @return array<int, object>
     */
    private function categoryChanges(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return DB::table('caravan_category_changes as cc')
            ->leftJoin('animal_categories as fc', 'fc.id', '=', 'cc.from_category_id')
            ->leftJoin('animal_subcategories as fs', 'fs.id', '=', 'cc.from_subcategory_id')
            ->leftJoin('animal_categories as tc', 'tc.id', '=', 'cc.to_category_id')
            ->leftJoin('animal_subcategories as ts', 'ts.id', '=', 'cc.to_subcategory_id')
            ->whereIn('cc.id', $ids)
            ->get([
                'cc.id',
                'fc.id as from_category_id', 'fc.name as from_category_name', 'fs.id as from_subcategory_id', 'fs.name as from_subcategory_name',
                'tc.id as to_category_id', 'tc.name as to_category_name', 'ts.id as to_subcategory_id', 'ts.name as to_subcategory_name',
            ])
            ->keyBy('id')
            ->all();
    }

    /**
     * @param array<int, int> $ids
     * @return array<int, object>
     */
    private function weights(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return DB::table('caravan_weights as w')
            ->leftJoin('weighing_types as wt', 'wt.id', '=', 'w.weighing_type_id')
            ->whereIn('w.id', $ids)
            ->get(['w.id', 'w.weight', 'w.weighing_date', 'wt.code as type_code'])
            ->keyBy('id')
            ->all();
    }

    /**
     * The category each animal has today, with names: the answer when no change came after.
     *
     * @param array<int, int> $caravanIds
     * @return array<int, object>
     */
    private function currentCategories(array $caravanIds): array
    {
        return DB::table('caravans as c')
            ->leftJoin('animal_categories as ac', 'ac.id', '=', 'c.category_id')
            ->leftJoin('animal_subcategories as sub', 'sub.id', '=', 'c.subcategory_id')
            ->whereIn('c.id', $caravanIds)
            ->get(['c.id', 'ac.id as category_id', 'ac.name as category_name', 'sub.id as subcategory_id', 'sub.name as subcategory_name'])
            ->keyBy('id')
            ->all();
    }

    /**
     * @param array<int, object> $changes
     * @param array<int, object> $weights
     * @param array<int, object> $currentCategories
     * @return array<string, mixed>
     */
    private function row(object $row, array $changes, array $weights, array $currentCategories): array
    {
        $ref = fn (mixed $id, mixed $name) => $id !== null ? ['id' => (int) $id, 'name' => $name] : null;
        $isWeaning = $row->type === ActivityMovementCriteria::KIND_WEANING;
        $identification = $row->identification !== null ? (string) $row->identification : null;
        $weight = $row->weight_id !== null ? ($weights[(int) $row->weight_id] ?? null) : null;

        [$before, $after, $basis] = $this->categories($row, $changes, $currentCategories, $isWeaning);

        $order = match (true) {
            $row->transfer_order_id !== null => ['type' => 'TRANSFER', 'id' => (int) $row->transfer_order_id, 'code' => $row->transfer_order_code],
            $row->weaning_order_id !== null => ['type' => 'WEANING', 'id' => (int) $row->weaning_order_id, 'code' => $row->weaning_order_code],
            ($row->service_order_id ?? null) !== null => ['type' => 'SERVICE', 'id' => (int) $row->service_order_id, 'code' => $row->service_order_code],
            default => null,
        };

        return [
            'id' => (int) $row->id,
            'kind' => $row->type,
            'movement_date' => substr((string) $row->movement_date, 0, 10),
            'order' => $order,
            'caravan_id' => (int) $row->caravan_id,
            'label' => AnimalLabel::of(
                $identification,
                $row->mother_identification !== null ? (string) $row->mother_identification : null,
                $row->sex,
            ),
            'sex' => $row->sex,
            'from_batch' => $ref($row->from_batch_id, $row->from_batch_name),
            'from_activity' => $ref($row->from_activity_id, $row->from_activity_name),
            'to_batch' => $ref($row->to_batch_id, $row->to_batch_name),
            'to_activity' => $ref($row->to_activity_id, $row->to_activity_name),
            'changes_activity' => $this->nullableInt($row->from_activity_id) !== $this->nullableInt($row->to_activity_id),
            'category_before' => $before,
            'category_after' => $after,
            'category_changed' => match ($basis) {
                'RECORDED' => !$this->sameCategory($before, $after),
                'UNCHANGED' => false,
                default => null,
            },
            'category_basis' => $basis,
            'weight_kg' => $weight !== null ? (float) $weight->weight : null,
            'weight_date' => $weight !== null ? substr((string) $weight->weighing_date, 0, 10) : null,
            'weight_is_batch_average' => $weight !== null ? in_array($weight->type_code, self::BATCH_AVERAGE_TYPES, true) : null,
        ];
    }

    /**
     * @param array<int, object> $changes
     * @param array<int, object> $currentCategories
     * @return array{0: ?array<string, mixed>, 1: ?array<string, mixed>, 2: string}
     */
    private function categories(object $row, array $changes, array $currentCategories, bool $isWeaning): array
    {
        $linked = $row->linked_change_id !== null ? ($changes[(int) $row->linked_change_id] ?? null) : null;
        if ($linked !== null) {
            return [
                $this->category($linked->from_category_id, $linked->from_category_name, $linked->from_subcategory_id, $linked->from_subcategory_name),
                $this->category($linked->to_category_id, $linked->to_category_name, $linked->to_subcategory_id, $linked->to_subcategory_name),
                'RECORDED',
            ];
        }

        // What the history says the animal was after the movement: the "from" of the next change,
        // or its category today when nothing changed since.
        $next = $row->next_change_id !== null ? ($changes[(int) $row->next_change_id] ?? null) : null;
        $current = $currentCategories[(int) $row->caravan_id] ?? null;
        $asOf = $next !== null
            ? $this->category($next->from_category_id, $next->from_category_name, $next->from_subcategory_id, $next->from_subcategory_name)
            : ($current !== null ? $this->category($current->category_id, $current->category_name, $current->subcategory_id, $current->subcategory_name) : null);

        $targetId = $isWeaning ? $row->weaning_target_category_id : $row->transfer_target_category_id;
        if ($targetId !== null) {
            $targetSubId = $isWeaning ? $row->weaning_target_subcategory_id : $row->transfer_target_subcategory_id;

            return [null, $this->declaredCategory((int) $targetId, $targetSubId !== null ? (int) $targetSubId : null), 'DECLARED'];
        }

        $mode = $isWeaning ? $row->weaning_category_mode : $row->transfer_category_mode;
        $hasOrder = ($isWeaning ? $row->weaning_order_id : $row->transfer_order_id) !== null;
        $unchanged = $hasOrder ? $mode === TransferOrderCategoryMode::KEEP->value : !$isWeaning;
        // A transfer that changed the category at the chute before C3 only left the system's own
        // mark in its note. The mark says a change happened; its value is never read from the text.
        if ($unchanged && !$isWeaning && str_contains((string) $row->observations, self::CATEGORY_NOTE_MARK)) {
            $unchanged = false;
        }

        return $unchanged ? [$asOf, $asOf, 'UNCHANGED'] : [null, $asOf, 'NOT_RECORDED'];
    }

    /** @return array<string, mixed>|null */
    private function category(mixed $categoryId, mixed $categoryName, mixed $subcategoryId, mixed $subcategoryName): ?array
    {
        if ($categoryId === null) {
            return null;
        }

        return [
            'id' => (int) $categoryId,
            'name' => (string) $categoryName,
            'subcategory' => $subcategoryId !== null ? ['id' => (int) $subcategoryId, 'name' => (string) $subcategoryName] : null,
            'label' => AnimalCategoryTextResolver::labelOf((string) $categoryName, $subcategoryName !== null ? (string) $subcategoryName : null),
        ];
    }

    /** @return array<string, mixed>|null */
    private function declaredCategory(int $categoryId, ?int $subcategoryId): ?array
    {
        if ($this->categoryNames === null) {
            $this->categoryNames = DB::table('animal_categories')->pluck('name', 'id')->all();
            $this->subcategoryNames = DB::table('animal_subcategories')->pluck('name', 'id')->all();
        }
        $name = $this->categoryNames[$categoryId] ?? null;
        if ($name === null) {
            return null;
        }
        $subcategoryName = $subcategoryId !== null ? ($this->subcategoryNames[$subcategoryId] ?? null) : null;

        return $this->category($categoryId, $name, $subcategoryName !== null ? $subcategoryId : null, $subcategoryName);
    }

    /**
     * @param array<string, mixed>|null $a
     * @param array<string, mixed>|null $b
     */
    private function sameCategory(?array $a, ?array $b): bool
    {
        return ($a['id'] ?? null) === ($b['id'] ?? null)
            && ($a['subcategory']['id'] ?? null) === ($b['subcategory']['id'] ?? null);
    }

    private function nullableInt(mixed $value): ?int
    {
        return $value !== null ? (int) $value : null;
    }

    /** @param array<string, mixed> $row */
    private function matchesAfterBuild(array $row, ActivityMovementCriteria $criteria): bool
    {
        if ($criteria->changesActivity !== null && $row['changes_activity'] !== $criteria->changesActivity) {
            return false;
        }
        if ($criteria->categoryId !== null) {
            $ids = [$row['category_before']['id'] ?? null, $row['category_after']['id'] ?? null];

            return in_array($criteria->categoryId, $ids, true);
        }

        return true;
    }
}

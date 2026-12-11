<?php

declare(strict_types=1);

namespace App\Application\DTOs;

use App\Core\Enums\BatchWeighingEntry;
use App\Core\Enums\ShrunkCondition;
use App\Core\Enums\WeighingTypeCode;
use App\Core\Exceptions\WeighingOrderDomainException;
use App\Core\ValueObjects\CageGroupWeighing;
use App\Core\ValueObjects\PaddockWeighingGroup;

/**
 * A paddock weighing as written down: one average per group (a category of one batch, or of
 * several weighed together), or the cages, each one saying which category and batches it carried.
 */
final readonly class RegisterPaddockWeighingDTO
{
    /**
     * @param  list<PaddockWeighingGroup>  $groups  BY_CATEGORY entry
     * @param  list<array{load: CageGroupWeighing, batchIds: list<int>}>  $cages  LOADS entry
     */
    public function __construct(
        public int $companyId,
        public ?int $userId,
        public int $paddockId,
        public WeighingTypeCode $type,
        public string $weighingDate,
        public ?string $weighingTime,
        public ShrunkCondition $shrunkCondition,
        public ?float $shrinkPct,
        public ?string $responsable,
        public ?string $observations,
        public BatchWeighingEntry $entry,
        public array $groups,
        public array $cages,
        public ?int $employeeId = null,
        public ?int $completedByEmployeeId = null,
    ) {}

    /**
     * @param  array<string, mixed>  $data  validated request
     *
     * @throws WeighingOrderDomainException
     */
    public static function fromArray(array $data, int $paddockId, int $companyId, ?int $userId): self
    {
        $type = WeighingTypeCode::from((string) $data['weighing_type']);
        $entry = BatchWeighingEntry::from((string) $data['entry']);

        $groups = [];
        $cages = [];
        if ($entry === BatchWeighingEntry::BY_CATEGORY) {
            foreach (array_values($data['averages']) as $average) {
                $groups[] = new PaddockWeighingGroup(
                    isset($average['category_id']) ? (int) $average['category_id'] : null,
                    self::batchIds($average['batch_ids']),
                    (int) $average['head_count'],
                    (float) $average['average_weight'],
                    $average['sex'] ?? null,
                );
            }
        } else {
            foreach (array_values($data['groups']) as $index => $group) {
                $batchIds = self::batchIds($group['batch_ids']);
                $cages[] = [
                    'load' => new CageGroupWeighing(
                        $index + 1,
                        (int) $group['head_count'],
                        (float) $group['gross_weight'],
                        (float) ($group['tare_weight'] ?? 0),
                        isset($group['category_id']) ? (int) $group['category_id'] : null,
                        batchId: count($batchIds) === 1 ? $batchIds[0] : null,
                        sex: $group['sex'] ?? null,
                    ),
                    'batchIds' => $batchIds,
                ];
            }
        }

        return new self(
            companyId: $companyId,
            userId: $userId,
            paddockId: $paddockId,
            type: $type,
            weighingDate: (string) $data['weighing_date'],
            weighingTime: $data['weighing_time'] ?? null,
            shrunkCondition: isset($data['shrunk_condition'])
                ? ShrunkCondition::from((string) $data['shrunk_condition'])
                : $type->defaultShrunkCondition(),
            shrinkPct: isset($data['shrink_pct']) ? (float) $data['shrink_pct'] : null,
            responsable: $data['responsable'] ?? null,
            observations: $data['observations'] ?? null,
            entry: $entry,
            groups: $groups,
            cages: $cages,
            employeeId: isset($data['employee_id']) ? (int) $data['employee_id'] : null,
            completedByEmployeeId: isset($data['completed_by_employee_id']) ? (int) $data['completed_by_employee_id'] : null,
        );
    }

    /**
     * @param  array<int, mixed>  $ids
     * @return list<int>
     */
    private static function batchIds(array $ids): array
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        sort($ids);

        return $ids;
    }
}

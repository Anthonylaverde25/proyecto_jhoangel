<?php

declare(strict_types=1);

namespace App\Application\DTOs\EntryOrders;

use App\Core\Entities\EntryOrderBreedEntity;
use App\Core\Entities\EntryOrderCategoryEntity;
use App\Core\Entities\EntryOrderDestinationEntity;
use App\Core\Enums\BatchNameMode;
use App\Core\Enums\DestinationSexScope;
use App\Core\Enums\SexComposition;
use App\Core\Enums\TroopCondition;
use App\Core\Exceptions\EntryOrderDomainException;
use App\Core\ValueObjects\EntryDestinationPlan;
use App\Core\ValueObjects\EntryTroop;

/**
 * What the "Nueva orden de ingreso" form sends: the troop, where its animals go (by category line
 * and sex), the name of its transit batch and whether the purchase is confirmed now or kept as a
 * draft. A draft may leave everything but its origin out.
 */
final readonly class StoreEntryOrderDTO
{
    /**
     * @param array<string, mixed> $troop validated troop fields
     */
    public function __construct(
        public int $companyId,
        public ?int $userId,
        public array $troop,
        public ?string $batchName,
        public BatchNameMode $batchNameMode,
        public bool $confirm,
        public ?int $employeeId = null,
        public bool $hasEmployeeId = false
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data, int $companyId, ?int $userId): self
    {
        return new self(
            companyId: $companyId,
            userId: $userId,
            troop: $data,
            batchName: isset($data['batch_name']) && trim((string) $data['batch_name']) !== '' ? trim((string) $data['batch_name']) : null,
            batchNameMode: BatchNameMode::tryFrom((string) ($data['batch_name_mode'] ?? '')) ?? BatchNameMode::CUSTOM,
            confirm: (bool) ($data['confirm'] ?? false),
            employeeId: isset($data['employee_id']) && $data['employee_id'] !== '' ? (int) $data['employee_id'] : null,
            hasEmployeeId: array_key_exists('employee_id', $data)
        );
    }

    /**
     * @throws EntryOrderDomainException
     */
    public function toDestinations(): EntryDestinationPlan
    {
        return self::destinationsOf($this->troop['destinations'] ?? []);
    }

    /**
     * Destination rules as sent: the line by its position (1, 2, 3…), the breed by its position
     * (null for every breed of the line), the sex it takes (ALL, M, H) and the own batch.
     *
     * @param mixed $rows
     */
    public static function destinationsOf(mixed $rows): EntryDestinationPlan
    {
        $rules = [];

        foreach (is_array($rows) ? $rows : [] as $row) {
            if (!isset($row['category_position'], $row['destination_batch_id']) || $row['destination_batch_id'] === '') {
                continue;
            }

            $rules[] = new EntryOrderDestinationEntity(
                categoryPosition: (int) $row['category_position'],
                sexScope: DestinationSexScope::tryFrom(strtoupper((string) ($row['sex_scope'] ?? 'ALL'))) ?? DestinationSexScope::ALL,
                batchId: (int) $row['destination_batch_id'],
                breedPosition: isset($row['breed_position']) && $row['breed_position'] !== '' ? (int) $row['breed_position'] : null
            );
        }

        return EntryDestinationPlan::of($rules);
    }

    public function toTroop(): EntryTroop
    {
        $t = $this->troop;
        $sex = SexComposition::tryFrom((string) ($t['sex_composition'] ?? ''));
        $breeds = [];

        foreach (array_values($t['breeds'] ?? []) as $index => $line) {
            $breeds[] = new EntryOrderBreedEntity(
                id: null,
                position: $index + 1,
                breedId: (int) $line['breed_id'],
                colorId: isset($line['color_id']) ? (int) $line['color_id'] : null,
                categoryPosition: isset($line['category_position']) && $line['category_position'] !== '' ? (int) $line['category_position'] : null,
                headCount: isset($line['head_count']) && $line['head_count'] !== '' ? (int) $line['head_count'] : null,
                maleCount: isset($line['male_count']) && $line['male_count'] !== '' ? (int) $line['male_count'] : null,
                femaleCount: isset($line['female_count']) && $line['female_count'] !== '' ? (int) $line['female_count'] : null
            );
        }

        $categories = [];

        foreach (array_values($t['categories'] ?? []) as $index => $line) {
            $categories[] = new EntryOrderCategoryEntity(
                id: null,
                position: $index + 1,
                categoryId: (int) $line['category_id'],
                headCount: isset($line['head_count']) && $line['head_count'] !== '' ? (int) $line['head_count'] : null
            );
        }

        $auction = isset($t['auction_number']) ? trim((string) $t['auction_number']) : '';

        return new EntryTroop(
            providerId: (int) $t['provider_id'],
            farmId: (int) $t['farm_id'],
            auctionNumber: $auction !== '' ? $auction : null,
            categories: $categories,
            sexComposition: $sex,
            maleCount: $sex === SexComposition::MIXED && isset($t['male_count']) ? (int) $t['male_count'] : null,
            femaleCount: $sex === SexComposition::MIXED && isset($t['female_count']) ? (int) $t['female_count'] : null,
            condition: TroopCondition::tryFrom((string) ($t['condition'] ?? '')),
            ageMinMonths: isset($t['age_min_months']) ? (int) $t['age_min_months'] : null,
            ageMaxMonths: isset($t['age_max_months']) ? (int) $t['age_max_months'] : null,
            knowsToEat: isset($t['knows_to_eat']) ? (bool) $t['knows_to_eat'] : null,
            tickVaccinated: isset($t['tick_vaccinated']) ? (bool) $t['tick_vaccinated'] : null,
            shrinkPercent: isset($t['shrink_percent']) ? (float) $t['shrink_percent'] : null,
            estimatedWeight: isset($t['estimated_weight']) ? (float) $t['estimated_weight'] : null,
            minWeight: isset($t['min_weight']) ? (float) $t['min_weight'] : null,
            maxWeight: isset($t['max_weight']) ? (float) $t['max_weight'] : null,
            purchaseDate: (string) $t['purchase_date'],
            responsable: self::text($t['responsable'] ?? null),
            observations: self::text($t['observations'] ?? null),
            breeds: $breeds
        );
    }

    private static function text(mixed $value): ?string
    {
        $value = trim((string) $value);

        return $value !== '' ? $value : null;
    }
}

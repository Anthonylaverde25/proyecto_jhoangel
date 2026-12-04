<?php

declare(strict_types=1);

namespace App\Application\DTOs\EntryOrders;

use App\Core\Enums\ArrivalFinding;
use App\Core\Enums\ReceptionMethod;
use App\Core\ValueObjects\EntryDestinationPlan;

/**
 * A reception of the animals of one DTE of an entry order: one line per caravan written down, by
 * hand (MANUAL) or from a scanned ING-03 sheet (SHEET, which names the sheet and the pages it
 * covers). Head of the DTE left out stay in transit unless `missingHeadCount` declares them as
 * never arriving, with a reason. A manual reception may instead confirm `receivedHeadCount`, the
 * head that arrived: that closes the DTE, and its caravans become optional. Any line may bring the weight and the body condition seen at
 * arrival (official scale 1 to 5), and what the chute saw on the animal (an injured eye, ear or limb).
 * Breed and category come by position, or as written on a sheet printed with words (`*_text`).
 * Head confirmed by count that went to more than one batch say how many went to each
 * (`headsByBatch`); with a single batch possible they all go there. The transit batch may not exist
 * yet: its head come under TRANSIT_KEY (a line without `batch_id`).
 *
 * Where the animals go can be decided at the reception (`destinations`, null to keep the order's):
 * it becomes the order's distribution from then on, as "Editar distribución" does. Or the reception
 * distributes by animal: each line names its batch (`batch_id`, or `to_transit`) and the head
 * without caravan are split among any of them — that is not kept as the order's distribution.
 */
final readonly class ReceiveDTO
{
    /**
     * @param list<array{caravana: string, sex: ?string, breed_position: ?int, category_position: ?int, weight: ?float, weight_is_average?: bool, body_condition: ?float, breed_text: ?string, color_text: ?string, category_text: ?string, arrival_findings: list<ArrivalFinding>, batch_id?: ?int, to_transit?: bool}> $animals
     * @param list<int> $pages pages of the receipt sheet this reception covers
     */
    public function __construct(
        public ReceptionMethod $method,
        public string $receivedAt,
        public ?int $dteId,
        public array $animals,
        public int $missingHeadCount = 0,
        public ?string $reason = null,
        public ?string $dteNumber = null,
        public ?int $receiptSheetId = null,
        public array $pages = [],
        public ?int $receivedHeadCount = null,
        public ?string $triNumber = null,
        /** @var array<int, int> batch id (TRANSIT_KEY for the transit batch) → head counted that went there */
        public array $headsByBatch = [],
        public ?EntryDestinationPlan $destinations = null,
        /** Why the animals go elsewhere than the plan said (optional): written on the deviation. */
        public ?string $destinationReason = null,
        /**
         * Head counted that went elsewhere than the plan, as the person who received them said it
         * (planned batch → actual batch, TRANSIT_KEY for the transit batch). Only a reception by
         * count needs it, when the plan sends the troop to several batches.
         *
         * @var list<array{planned: int, actual: int, head: int}>
         */
        public array $declaredDeviations = [],
        public ?int $completedByEmployeeId = null
    ) {
    }

    /** The key of the head counted for the transit batch, which a reception may create. */
    public const TRANSIT_KEY = 0;

    /** Some animal or some head counted goes to the transit batch by the reception's own choice. */
    public function wantsTransit(): bool
    {
        return isset($this->headsByBatch[self::TRANSIT_KEY])
            || array_filter($this->animals, fn (array $a) => $a['to_transit'] ?? false) !== [];
    }

    /**
     * The own batches the reception names by itself — an animal's batch, a batch of its split —,
     * beyond what the order's distribution says. Distributed by animal at the chute.
     *
     * @return list<int>
     */
    public function namedBatchIds(): array
    {
        $ids = array_filter(array_keys($this->headsByBatch), fn (int $id) => $id > 0);

        foreach ($this->animals as $animal) {
            if (($animal['batch_id'] ?? null) !== null) {
                $ids[] = (int) $animal['batch_id'];
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * The same reception with the transit batch's head under its id, once it exists.
     */
    public function withTransitBatch(?int $transitBatchId): self
    {
        if (!isset($this->headsByBatch[self::TRANSIT_KEY])) {
            return $this;
        }

        $byBatch = $this->headsByBatch;
        $transit = $byBatch[self::TRANSIT_KEY];
        unset($byBatch[self::TRANSIT_KEY]);

        if ($transitBatchId !== null) {
            $byBatch[$transitBatchId] = ($byBatch[$transitBatchId] ?? 0) + $transit;
        } elseif ($transit > 0) {
            // No transit batch to take them: the split check reports the unknown batch.
            $byBatch[-1] = $transit;
        }

        return new self(
            $this->method,
            $this->receivedAt,
            $this->dteId,
            $this->animals,
            $this->missingHeadCount,
            $this->reason,
            $this->dteNumber,
            $this->receiptSheetId,
            $this->pages,
            $this->receivedHeadCount,
            $this->triNumber,
            $byBatch,
            $this->destinations,
            $this->destinationReason,
            array_map(
                fn (array $d) => $d['actual'] === self::TRANSIT_KEY ? [...$d, 'actual' => $transitBatchId ?? -1] : $d,
                $this->declaredDeviations
            ),
            $this->completedByEmployeeId
        );
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $reason = trim((string) ($data['reason'] ?? ''));

        return new self(
            method: ReceptionMethod::from(strtoupper((string) $data['method'])),
            receivedAt: (string) $data['received_at'],
            dteId: isset($data['dte_id']) && $data['dte_id'] !== '' ? (int) $data['dte_id'] : null,
            animals: self::animals($data['animals'] ?? []),
            missingHeadCount: (int) ($data['missing_head_count'] ?? 0),
            reason: $reason !== '' ? $reason : null,
            // A DTE loaded in the same step ("Registrar viaje"): found by its number, it has no id yet.
            dteNumber: isset($data['dte_number']) && trim((string) $data['dte_number']) !== '' ? trim((string) $data['dte_number']) : null,
            receiptSheetId: isset($data['receipt_sheet_id']) && $data['receipt_sheet_id'] !== '' ? (int) $data['receipt_sheet_id'] : null,
            pages: array_map('intval', array_values($data['pages'] ?? [])),
            receivedHeadCount: isset($data['received_head_count']) && $data['received_head_count'] !== '' ? (int) $data['received_head_count'] : null,
            triNumber: isset($data['tri_number']) && trim((string) $data['tri_number']) !== '' ? trim((string) $data['tri_number']) : null,
            headsByBatch: self::headsByBatch($data['heads_by_batch'] ?? []),
            destinations: array_key_exists('destinations', $data) && is_array($data['destinations'])
                ? StoreEntryOrderDTO::destinationsOf($data['destinations'])
                : null,
            destinationReason: isset($data['destination_reason']) && trim((string) $data['destination_reason']) !== ''
                ? trim((string) $data['destination_reason'])
                : null,
            declaredDeviations: array_values(array_map(fn (array $row) => [
                'planned' => (int) $row['planned_batch_id'],
                'actual' => isset($row['actual_batch_id']) && $row['actual_batch_id'] !== '' ? (int) $row['actual_batch_id'] : self::TRANSIT_KEY,
                'head' => (int) $row['head_count'],
            ], is_array($data['declared_deviations'] ?? null) ? $data['declared_deviations'] : [])),
            completedByEmployeeId: isset($data['completed_by_employee_id']) && $data['completed_by_employee_id'] !== ''
                ? (int) $data['completed_by_employee_id']
                : null
        );
    }

    /**
     * @param mixed $rows list of {batch_id, head_count}; without batch_id, the transit batch
     * @return array<int, int>
     */
    private static function headsByBatch(mixed $rows): array
    {
        $byBatch = [];

        foreach (is_array($rows) ? $rows : [] as $row) {
            $key = isset($row['batch_id']) && $row['batch_id'] !== '' ? (int) $row['batch_id'] : self::TRANSIT_KEY;
            $byBatch[$key] = ($byBatch[$key] ?? 0) + (int) ($row['head_count'] ?? 0);
        }

        return $byBatch;
    }

    /**
     * Every animal of a DTE received on one day: what "Registrar ingreso" does, with the DTE and the
     * animals in hand at once. Head of the DTE that did not come off the truck are declared, with
     * why (`missingHeadCount`, `reason`): a registration leaves nothing in transit.
     *
     * @param array<int, array<string, mixed>> $animals
     */
    public static function wholeDte(?string $dteNumber, string $receivedAt, array $animals, int $missingHeadCount = 0, ?string $reason = null): self
    {
        $reason = trim((string) $reason);

        return new self(
            method: ReceptionMethod::MANUAL,
            receivedAt: $receivedAt,
            dteId: null,
            animals: self::animals($animals),
            missingHeadCount: $missingHeadCount,
            reason: $reason !== '' ? $reason : null,
            dteNumber: $dteNumber
        );
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @return list<array{caravana: string, sex: ?string, breed_position: ?int, category_position: ?int, weight: ?float, weight_is_average?: bool, body_condition: ?float, breed_text: ?string, color_text: ?string, category_text: ?string, arrival_findings: list<ArrivalFinding>, batch_id: ?int, to_transit: bool}>
     */
    private static function animals(array $rows): array
    {
        $filled = fn (array $row, string $key): bool => isset($row[$key]) && trim((string) $row[$key]) !== '';
        $text = fn (array $row, string $key): ?string => $filled($row, $key) ? trim((string) $row[$key]) : null;

        return array_map(fn (array $row) => [
            'caravana' => trim((string) ($row['caravana'] ?? '')),
            'sex' => $filled($row, 'sex') ? strtoupper(trim((string) $row['sex'])) : null,
            'breed_position' => $filled($row, 'breed_position') ? (int) $row['breed_position'] : null,
            'category_position' => $filled($row, 'category_position') ? (int) $row['category_position'] : null,
            'weight' => $filled($row, 'weight') ? (float) $row['weight'] : null,
            'weight_is_average' => filter_var($row['weight_is_average'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'body_condition' => $filled($row, 'body_condition') ? (float) $row['body_condition'] : null,
            'breed_text' => $text($row, 'breed_text'),
            'color_text' => $text($row, 'color_text'),
            'category_text' => $text($row, 'category_text'),
            'arrival_findings' => self::findings($row['arrival_findings'] ?? []),
            // Distributed by animal at the chute: its own batch, or the transit batch.
            'batch_id' => $filled($row, 'batch_id') ? (int) $row['batch_id'] : null,
            'to_transit' => filter_var($row['to_transit'] ?? false, FILTER_VALIDATE_BOOLEAN),
        ], array_values($rows));
    }

    /**
     * Each finding once, whatever the order or repetition it came in.
     *
     * @param mixed $codes
     * @return list<ArrivalFinding>
     */
    private static function findings(mixed $codes): array
    {
        $findings = [];

        foreach (is_array($codes) ? $codes : [] as $code) {
            $finding = ArrivalFinding::tryFrom(strtoupper(trim((string) $code)));

            if ($finding !== null) {
                $findings[$finding->value] = $finding;
            }
        }

        return array_values($findings);
    }
}

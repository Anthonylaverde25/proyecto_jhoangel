<?php

declare(strict_types=1);

namespace App\Application\Services\Lser01;

use App\Core\Entities\CaravanEntity;
use App\Core\Enums\AnimalSex;
use App\Core\Exceptions\DomainException;
use App\Core\Interfaces\ICaravanRepository;
use App\Core\Interfaces\IServiceOrderRepository;
use App\Core\Services\BullServiceFitnessPolicy;
use App\Core\ValueObjects\CaravanNumber;

/**
 * What an LSER-01 sheet says, crossed against the records: the bulls that went out and the females
 * with the batch written next to each one. Every blocking problem is collected, never the first one
 * only, so the repair screen shows the whole sheet at once.
 */
final class Lser01SheetChecker
{
    public function __construct(
        private readonly ICaravanRepository $caravans,
        private readonly IServiceOrderRepository $orders,
        private readonly BullServiceFitnessPolicy $fitness,
    ) {
    }

    /**
     * @param list<string> $tags
     * @return array{0: list<int>, 1: list<array{field: string, code: string, message: string}>}
     */
    public function bulls(array $tags, int $companyId): array
    {
        $ids = [];
        $errors = [];
        $seen = [];

        foreach ($tags as $tag) {
            $key = mb_strtoupper($tag);
            if (isset($seen[$key])) {
                $errors[] = $this->header('BULL_DUPLICATED', "El toro '{$tag}' figura dos veces en la planilla.");
                continue;
            }
            $seen[$key] = true;

            $bull = $this->find($tag);
            if ($bull === null) {
                $errors[] = $this->header('BULL_NOT_FOUND', "No existe la caravana de toro '{$tag}'.");
                continue;
            }
            if ($bull->getSex() !== AnimalSex::MALE) {
                $errors[] = $this->header('BULL_NOT_MALE', "La caravana '{$tag}' no corresponde a un macho.");
                continue;
            }

            $id = (int) $bull->getId();
            try {
                $this->fitness->assertFit($id, $companyId, $tag);
            } catch (DomainException $e) {
                $errors[] = $this->header('BULL_NOT_FIT', $e->getMessage());
            }
            // A planned order is not active yet: only another running service holds the bull.
            if ($this->orders->findActiveOrdersByCaravans([$id], $companyId) !== []) {
                $errors[] = $this->header('IN_ACTIVE_ORDER', "El toro '{$tag}' ya está en otra orden de servicio activa.");
            }
            if ($this->caravans->findIdsInExternalBatches([$id]) !== []) {
                $errors[] = $this->header('EXTERNAL_BATCH', "El toro '{$tag}' está en un lote externo.");
            }
            $ids[] = $id;
        }

        return [$ids, $errors];
    }

    /**
     * @param array<int, array{caravana: string, lote_id: ?int, observations: ?string}> $rows
     * @param array<int, string> $batchNames the order's batches by id
     * @return array{
     *     0: list<int>,
     *     1: list<array{row_index: int, caravana: string, errors: list<array{code: string, message: string}>}>,
     *     2: list<array{code: string, caravana: string, message: string}>
     * }
     */
    public function rows(array $rows, array $batchNames, int $companyId): array
    {
        $listed = [];
        $errorsByRow = [];
        $warnings = [];
        $seen = [];

        foreach ($rows as $index => $row) {
            $tag = $row['caravana'];
            if ($tag === '') {
                // Blank lines of the printed grid, not a missing animal.
                continue;
            }

            $key = mb_strtoupper($tag);
            if (isset($seen[$key])) {
                $errorsByRow[$index][] = $this->row('DUPLICATED_IN_SHEET', "La caravana '{$tag}' ya figura en la fila " . ($seen[$key] + 1) . '.');
                continue;
            }
            $seen[$key] = $index;

            // The batch written on the line must be one the order serves (the repair flow).
            $written = $row['lote_id'];
            if ($written !== null && !isset($batchNames[$written])) {
                $errorsByRow[$index][] = $this->row('BATCH_NOT_IN_ORDER', "El lote {$written} anotado para '{$tag}' no es de esta orden.");
            }

            $female = $this->find($tag);
            if ($female === null) {
                $errorsByRow[$index][] = $this->row('NOT_FOUND', "No existe la caravana '{$tag}'.");
                continue;
            }
            if ($female->getSex() !== AnimalSex::FEMALE) {
                $errorsByRow[$index][] = $this->row('NOT_FEMALE', "La caravana '{$tag}' no corresponde a una hembra.");
                continue;
            }

            $batchId = $female->getBatchId();
            if ($batchId === null || !isset($batchNames[$batchId])) {
                $errorsByRow[$index][] = $this->row(
                    'NOT_IN_ORDER_BATCH',
                    "La hembra '{$tag}' no está en ningún lote de la orden. Transferila a uno de ellos o borrá la fila."
                );
            } elseif ($written !== null && isset($batchNames[$written]) && $written !== $batchId) {
                // The record wins, the difference is shown: she serves with the batch she is in.
                $warnings[] = [
                    'code' => 'BATCH_MISMATCH',
                    'caravana' => $tag,
                    'message' => "La hoja anota a '{$tag}' en {$batchNames[$written]}, pero está en {$batchNames[$batchId]}: entra al servicio con {$batchNames[$batchId]}.",
                ];
            }

            if ($female->isReproductiveCategory() === false) {
                $category = $female->getCategoryName() ?? 'de una categoría no reproductiva';
                $errorsByRow[$index][] = $this->row('NOT_BREEDING_CATEGORY', "La caravana '{$tag}' es {$category}: no entra a servicio.");
            }
            if ($female->hasActiveGestation()) {
                $errorsByRow[$index][] = $this->row('PREGNANT', "La hembra '{$tag}' tiene una preñez activa.");
            }

            $listed[$index] = $female;
        }

        $ids = array_map(static fn (CaravanEntity $c): int => (int) $c->getId(), $listed);
        $active = array_map('intval', $this->orders->findActiveOrdersByCaravans(array_values($ids), $companyId));
        foreach ($listed as $index => $female) {
            if (in_array((int) $female->getId(), $active, true)) {
                $errorsByRow[$index][] = $this->row('IN_ACTIVE_ORDER', "La hembra '{$female->getIdentification()->getValue()}' ya está en otra orden de servicio activa.");
            }
        }

        ksort($errorsByRow);
        $rowErrors = [];
        foreach ($errorsByRow as $index => $errors) {
            $rowErrors[] = ['row_index' => $index, 'caravana' => $rows[$index]['caravana'], 'errors' => $errors];
        }

        return [array_values($ids), $rowErrors, $warnings];
    }

    private function find(string $tag): ?CaravanEntity
    {
        return trim($tag) === '' ? null : $this->caravans->findByIdentification(new CaravanNumber($tag));
    }

    /** @return array{code: string, message: string} */
    private function row(string $code, string $message): array
    {
        return ['code' => $code, 'message' => $message];
    }

    /** @return array{field: string, code: string, message: string} */
    private function header(string $code, string $message): array
    {
        return ['field' => 'toros', 'code' => $code, 'message' => $message];
    }
}

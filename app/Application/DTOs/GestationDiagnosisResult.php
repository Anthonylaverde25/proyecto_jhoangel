<?php

declare(strict_types=1);

namespace App\Application\DTOs;

use App\Core\Entities\CaravanEntity;
use App\Core\ValueObjects\ConceptionOutsideService;

/**
 * A recorded tacto, and what it left to settle: the months may place the conception outside the
 * service (recorded anyway, with an open incident on the order).
 */
final readonly class GestationDiagnosisResult
{
    public function __construct(
        public CaravanEntity $caravan,
        public ?ConceptionOutsideService $conceptionOutsideService = null
    ) {
    }

    /**
     * What the screens, the assistant and MCP show next to the row. Null when nothing to settle.
     *
     * @return array{caravan_id: int, identification: string, direction: string, days: int, declared_months: float, implied_conception_date: string, boundary_date: string, message: string}|null
     */
    public function conceptionWarning(): ?array
    {
        $outside = $this->conceptionOutsideService;
        if ($outside === null) {
            return null;
        }

        $identification = $this->caravan->getIdentification()->getValue();

        return [
            'caravan_id' => (int) $this->caravan->getId(),
            'identification' => $identification,
            'direction' => $outside->direction,
            'days' => $outside->days,
            'declared_months' => $outside->declaredMonths,
            'implied_conception_date' => $outside->impliedConceptionDate,
            'boundary_date' => $outside->boundaryDate,
            'message' => self::message($identification, $outside),
        ];
    }

    public static function message(string $identification, ConceptionOutsideService $outside): string
    {
        $months = rtrim(rtrim(number_format($outside->declaredMonths, 1, ',', ''), '0'), ',');
        $conception = self::day($outside->impliedConceptionDate);
        $boundary = self::day($outside->boundaryDate);

        return $outside->isBefore()
            ? "{$identification}: con {$months} meses la concepción cae el {$conception}, {$outside->days} días antes de que empezara su servicio ({$boundary}). Revisá los meses o la fecha del servicio; si ya venía preñada, el toro de la orden no queda como padre."
            : "{$identification}: con {$months} meses la concepción cae el {$conception}, {$outside->days} días después de que terminó su servicio ({$boundary}). Revisá los meses o la salida de los toros; el toro de la orden no queda como padre.";
    }

    private static function day(string $date): string
    {
        return date('d/m/Y', (int) strtotime($date));
    }
}

<?php

declare(strict_types=1);

namespace App\Application\UseCases\ExitOrders;

use App\Core\Enums\FemaleReproductiveVerdict;
use App\Core\Enums\ServiceOrderStatus;
use App\Core\Interfaces\IServiceSaleRepository;

/**
 * What selling these animals does to the services they are in, told before confirming. It never
 * stops the sale: the bulls and females that serve leave as they would, and the user decides with
 * the consequences in sight (ExitServiceSettlement writes them).
 */
final class ForecastExitServiceUseCase
{
    public function __construct(private readonly IServiceSaleRepository $sales)
    {
    }

    /**
     * @param list<int> $caravanIds
     * @return list<array{severity: string, message: string}>
     */
    public function __invoke(array $caravanIds, string $date, int $companyId): array
    {
        $day = date('d/m/Y', (int) strtotime($date));
        $notices = [];
        $bullsSold = [];

        $females = [];
        foreach ($this->sales->exposedFemales($caravanIds) as $female) {
            $females[$female['order_id']][] = $female;
        }

        $byOrder = [];
        foreach ($this->sales->bullsInOrders($caravanIds, $companyId) as $bull) {
            $byOrder[$bull['order_id']][] = $bull;
        }
        foreach ($byOrder as $orderId => $bulls) {
            $first = $bulls[0];
            $tags = self::tags(array_column($bulls, 'identification'));
            $plural = count($bulls) > 1;
            $remaining = array_diff($this->sales->activeBullIds($orderId), array_column($bulls, 'caravan_id'));

            if ($first['order_status'] !== ServiceOrderStatus::APPROVED->value) {
                $notices[] = self::info("{$tags} estaba" . ($plural ? 'n' : '') . " planificado" . ($plural ? 's' : '')
                    . " para {$first['order_code']}: sale" . ($plural ? 'n' : '') . ' del plan'
                    . ($remaining === [] ? ' y la orden queda sin toros.' : '.'));
                continue;
            }

            $bullsSold[$orderId] = $remaining === [];
            $where = $first['paddock'] !== null ? " en {$first['paddock']}" : '';
            $notices[] = match (true) {
                $remaining === [] && !$first['insemination'] => self::warning(
                    "{$first['order_code']} se queda sin toros: la venta retira a {$tags} y el servicio termina el {$day}. "
                        . ($this->sales->openExposureCount($orderId) > count($females[$orderId] ?? [])
                            ? 'La orden pasa al tacto.'
                            : 'Sus vientres también se venden: no le queda nadie por tactar.')
                ),
                $remaining === [] => self::warning(
                    "{$tags} " . ($plural ? 'son los toros' : 'es el toro') . " de repaso de {$first['order_code']}: la venta "
                        . ($plural ? 'los' : 'lo') . ' retira y la inseminación sigue sin repaso.'
                ),
                default => self::warning(
                    "{$tags} " . ($plural ? 'sirven' : 'sirve') . " en {$first['order_code']}{$where}: la venta "
                        . ($plural ? 'los' : 'lo') . " retira del servicio el {$day}."
                ),
            };
        }

        foreach ($females as $orderId => $rows) {
            $code = $rows[0]['order_code'];
            $pregnant = array_filter($rows, static fn (array $row): bool => $row['reproductive_status'] === FemaleReproductiveVerdict::PREGNANT->value);
            $undiagnosed = count($rows) - count($pregnant);

            if ($undiagnosed > 0) {
                $notices[] = self::warning($undiagnosed === 1 && count($rows) === 1
                    ? "{$rows[0]['identification']} está en servicio con {$code}: se vende sin tacto."
                    : "{$undiagnosed} vientres en servicio con {$code} se venden sin tacto.");
            }
            if ($pregnant !== []) {
                $notices[] = self::info(count($pregnant) === 1
                    ? reset($pregnant)['identification'] . " se vende preñada (tacto de {$code})."
                    : count($pregnant) . " vientres de {$code} se venden preñados.");
            }

            // Its bulls stay out, alone: not when the sale takes them too.
            $leftAlone = ($bullsSold[$orderId] ?? false) === false
                && array_diff($this->sales->activeBullIds($orderId), $caravanIds) !== []
                && $this->sales->openExposureCount($orderId) <= count($rows);
            if ($leftAlone) {
                $notices[] = self::warning(
                    "{$code} se queda sin vientres: su servicio termina el {$day} y los toros quedan solos en "
                        . ($this->sales->currentPaddockOf($orderId) ?? 'el potrero') . ' hasta que los retires.'
                );
            }
        }

        return $notices;
    }

    /** @param list<string> $tags */
    private static function tags(array $tags): string
    {
        $last = array_pop($tags);

        return $tags === [] ? (string) $last : implode(', ', $tags) . " y {$last}";
    }

    /** @return array{severity: string, message: string} */
    private static function warning(string $message): array
    {
        return ['severity' => 'warning', 'message' => $message];
    }

    /** @return array{severity: string, message: string} */
    private static function info(string $message): array
    {
        return ['severity' => 'info', 'message' => $message];
    }
}

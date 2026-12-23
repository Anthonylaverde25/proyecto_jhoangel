<?php

declare(strict_types=1);

namespace App\Core\ValueObjects;

use App\Core\Enums\PaddockEnvironment;
use App\Core\Exceptions\PaddockException;

/**
 * A kind of land present in a paddock and the hectares it takes up ("60.00"), null when the producer
 * knows it is there but not how much.
 */
final readonly class PaddockEnvironmentArea
{
    private const MAX_HECTARES = 100000000;

    public function __construct(
        public PaddockEnvironment $environment,
        public ?string $areaHa,
    ) {
    }

    /**
     * What the producer declares of one paddock, highest land first. Each kind appears once. The sum
     * may exceed the paddock's surface: the screen warns, the person decides.
     *
     * @param list<array{environment: PaddockEnvironment, area_ha: ?string}> $rows
     * @return list<self>
     */
    public static function declareAll(array $rows): array
    {
        $declared = [];
        foreach ($rows as $index => $row) {
            if (isset($declared[$row['environment']->order()])) {
                throw PaddockException::on("environments.{$index}.environment", "{$row['environment']->label()} está repetido.");
            }
            $declared[$row['environment']->order()] = new self($row['environment'], self::cleanArea($row['area_ha'], "environments.{$index}.area_ha"));
        }
        ksort($declared);

        return array_values($declared);
    }

    private static function cleanArea(?string $areaHa, string $field): ?string
    {
        $raw = str_replace(',', '.', trim((string) $areaHa));
        if ($raw === '') {
            return null;
        }
        // Rounded first: 0.001 ha would be kept as zero.
        if (!is_numeric($raw) || round((float) $raw, 2) <= 0 || (float) $raw >= self::MAX_HECTARES) {
            throw PaddockException::on($field, 'Las hectáreas tienen que ser un número mayor que cero.');
        }

        return number_format((float) $raw, 2, '.', '');
    }
}

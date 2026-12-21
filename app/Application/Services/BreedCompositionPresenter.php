<?php

declare(strict_types=1);

namespace App\Application\Services;

use App\Core\Enums\BreedSource;
use App\Core\Interfaces\IBreedRepository;
use App\Core\ValueObjects\BreedComposition;
use App\Core\ValueObjects\CalfBreedProposal;

/**
 * How a breed composition is shown (D11, DU5): percentages, the largest first, a tie with the
 * sire's breed first, "sin detalle" last; the fraction for a tooltip. E.g. "Cruza · 75 % Angus ·
 * 25 % Hereford", or "Angus · 93,75 % Angus · 6,25 % Hereford · pura por umbral de la empresa".
 */
final class BreedCompositionPresenter
{
    public const UNKNOWN_LABEL = 'Sin detalle';
    public const THRESHOLD_NOTE = 'pura por umbral de la empresa';

    /** @var array<int, string>|null */
    private ?array $names = null;

    public function __construct(private readonly IBreedRepository $breeds)
    {
    }

    /**
     * @return array{
     *     breed_id: int|null, breed_name: string|null, breed_source: string|null, by_threshold: bool,
     *     shares: list<array{breed_id: int|null, breed_name: string, share: int, percent: float, fraction: string}>,
     *     text: string|null
     * }
     */
    public function describe(?int $breedId, ?BreedSource $source, ?BreedComposition $composition, ?BreedComposition $sire = null, ?bool $byThreshold = null): array
    {
        $names = $this->names();
        $breedName = $breedId !== null ? ($names[$breedId] ?? null) : null;
        $shares = [];
        foreach ($composition?->ordered($sire) ?? [] as $row) {
            $shares[] = [
                'breed_id' => $row['breed_id'],
                'breed_name' => $row['breed_id'] !== null ? ($names[$row['breed_id']] ?? '—') : self::UNKNOWN_LABEL,
                'share' => $row['share'],
                'percent' => round(BreedComposition::percent($row['share']), 2, PHP_ROUND_HALF_EVEN),
                'fraction' => BreedComposition::fraction($row['share']),
            ];
        }

        // Pure by threshold: calculated as a breed it does not wholly carry (D13).
        $byThreshold ??= $source === BreedSource::CALCULATED
            && $breedId !== null && $composition !== null
            && $composition->shareOf($breedId) > 0 && !$composition->isWholly($breedId);

        return [
            'breed_id' => $breedId,
            'breed_name' => $breedName,
            'breed_source' => $source?->value,
            'by_threshold' => $byThreshold,
            'shares' => $shares,
            'text' => $this->text($breedName, $shares, $byThreshold),
        ];
    }

    /**
     * @return array<string, mixed> describe() plus the reason when no breed could be proposed
     */
    public function describeProposal(CalfBreedProposal $proposal): array
    {
        return $this->describe($proposal->breedId, BreedSource::CALCULATED, $proposal->composition, $proposal->sireComposition, $proposal->byThreshold) + [
            'reason' => $proposal->reason?->value,
            'reason_label' => $proposal->reason?->label(),
        ];
    }

    /** "93,75 %", "75 %", "96,88 %". */
    public static function percentText(float $percent): string
    {
        $text = rtrim(rtrim(number_format($percent, 2, ',', '.'), '0'), ',');

        return "{$text} %";
    }

    /**
     * @param list<array{breed_id: int|null, breed_name: string, share: int, percent: float, fraction: string}> $shares
     */
    private function text(?string $breedName, array $shares, bool $byThreshold): ?string
    {
        if ($breedName === null && $shares === []) {
            return null;
        }
        // The whole animal is what its name says: nothing to add.
        $implicit = count($shares) === 1 && ($shares[0]['breed_name'] === $breedName || $shares[0]['breed_id'] === null);
        if ($shares === [] || $implicit) {
            return $breedName;
        }

        $parts = array_map(static fn (array $s): string => self::percentText($s['percent']) . ' ' . $s['breed_name'], $shares);
        $text = ($breedName ?? 'Sin raza') . ' · ' . implode(' · ', $parts);

        return $byThreshold ? $text . ' · ' . self::THRESHOLD_NOTE : $text;
    }

    /** @return array<int, string> */
    private function names(): array
    {
        if ($this->names === null) {
            $this->names = [];
            foreach ($this->breeds->getAll() as $breed) {
                $this->names[(int) $breed->getId()] = $breed->getName();
            }
        }

        return $this->names;
    }
}

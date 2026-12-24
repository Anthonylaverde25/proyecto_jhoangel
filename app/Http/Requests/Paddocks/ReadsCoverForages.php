<?php

declare(strict_types=1);

namespace App\Http\Requests\Paddocks;

use App\Core\ValueObjects\CoverForage;

/** The plants of a paddock's use as the client sends them; whether they are right is the domain's. */
trait ReadsCoverForages
{
    /** @return array<string, mixed> */
    private function forageRules(): array
    {
        return [
            'forages.*.forage_id' => ['required', 'integer'],
            'forages.*.sown_on' => ['nullable', 'date_format:Y-m-d'],
        ];
    }

    /** @return array<string, string> */
    private function forageMessages(): array
    {
        return ['forages.*.sown_on.date_format' => 'La fecha tiene el formato AAAA-MM-DD.'];
    }

    /** @return list<CoverForage> */
    public function forages(): array
    {
        return array_values(array_map(
            static fn (array $row): CoverForage => new CoverForage((int) $row['forage_id'], $row['sown_on'] ?? null),
            $this->validated('forages') ?? [],
        ));
    }
}

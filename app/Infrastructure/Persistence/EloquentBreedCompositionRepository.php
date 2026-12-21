<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Core\Enums\BreedSource;
use App\Core\Interfaces\IBreedCompositionRepository;
use App\Core\ValueObjects\BreedComposition;
use Illuminate\Support\Facades\DB;

final class EloquentBreedCompositionRepository implements IBreedCompositionRepository
{
    public function forCaravans(array $caravanIds): array
    {
        $ids = array_values(array_unique(array_map('intval', $caravanIds)));
        if ($ids === []) {
            return [];
        }

        $animals = DB::table('caravans as c')
            ->leftJoin('breeds as b', 'b.id', '=', 'c.breed_id')
            ->whereIn('c.id', $ids)
            ->get(['c.id', 'c.breed_id', 'b.is_crossbred']);
        $shares = $this->sharesOf($ids);

        $compositions = [];
        foreach ($animals as $animal) {
            $id = (int) $animal->id;
            $compositions[$id] = isset($shares[$id])
                ? BreedComposition::fromShares($shares[$id])
                : $this->implicit($animal->breed_id !== null ? (int) $animal->breed_id : null, (bool) $animal->is_crossbred);
        }

        return $compositions;
    }

    public function forSemenSires(array $semenSireIds): array
    {
        $ids = array_values(array_unique(array_map('intval', $semenSireIds)));
        if ($ids === []) {
            return [];
        }

        $sires = DB::table('semen_sires as s')
            ->leftJoin('breeds as b', 'b.id', '=', 's.breed_id')
            ->whereIn('s.id', $ids)
            ->get(['s.id', 's.breed_id', 's.caravan_id', 'b.is_crossbred']);
        $bullIds = $sires->pluck('caravan_id')->filter()->map(fn ($id): int => (int) $id)->values()->all();
        $bulls = $this->forCaravans($bullIds);

        $compositions = [];
        foreach ($sires as $sire) {
            $compositions[(int) $sire->id] = $sire->caravan_id !== null
                ? ($bulls[(int) $sire->caravan_id] ?? null)
                : $this->implicit($sire->breed_id !== null ? (int) $sire->breed_id : null, (bool) $sire->is_crossbred);
        }

        return $compositions;
    }

    public function crossbredBreedId(): ?int
    {
        $id = DB::table('breeds')->where('is_crossbred', true)->orderBy('id')->value('id');

        return $id !== null ? (int) $id : null;
    }

    public function save(int $caravanId, ?int $breedId, BreedSource $source, ?BreedComposition $composition): void
    {
        DB::table('caravans')->where('id', $caravanId)->update([
            'breed_id' => $breedId,
            'breed_source' => $source->value,
            'updated_at' => now(),
        ]);

        DB::table('caravan_breed_shares')->where('caravan_id', $caravanId)->delete();

        if ($composition === null || $source === BreedSource::DECLARED || $this->isImplicit($composition, $breedId)) {
            return;
        }

        $now = now();
        $rows = [];
        // One row per breed; "sin detalle" is a single key of the composition, so I3 holds.
        foreach ($composition->shares() as $key => $share) {
            $rows[] = [
                'caravan_id' => $caravanId,
                'breed_id' => $key === BreedComposition::UNKNOWN ? null : $key,
                'share' => $share,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }
        DB::table('caravan_breed_shares')->insert($rows);
    }

    public function breedStates(array $caravanIds): array
    {
        $ids = array_values(array_unique(array_map('intval', $caravanIds)));
        if ($ids === []) {
            return [];
        }

        $rows = DB::table('caravans as c')
            ->leftJoin('caravan_lineage as l', 'l.caravan_id', '=', 'c.id')
            ->whereIn('c.id', $ids)
            ->get(['c.id', 'c.breed_id', 'c.breed_source', 'c.company_id', 'l.id as lineage_id', 'l.birth_date']);

        $states = [];
        foreach ($rows as $row) {
            $states[(int) $row->id] = [
                'breed_id' => $row->breed_id !== null ? (int) $row->breed_id : null,
                'source' => BreedSource::tryFrom((string) $row->breed_source) ?? BreedSource::DECLARED,
                // Born here = registered by a calving, which is what creates the lineage (D15).
                'born_here' => $row->lineage_id !== null,
                'birth_date' => $row->birth_date !== null ? substr((string) $row->birth_date, 0, 10) : null,
                'company_id' => (int) $row->company_id,
            ];
        }

        return $states;
    }

    public function childrenOf(array $parentIds): array
    {
        $ids = array_values(array_unique(array_map('intval', $parentIds)));
        if ($ids === []) {
            return [];
        }

        return DB::table('caravan_lineage')
            ->where(fn ($q) => $q->whereIn('mother_id', $ids)->orWhereIn('father_id', $ids))
            ->pluck('caravan_id')
            ->map(fn ($id): int => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    public function siresOf(array $calfIds): array
    {
        $ids = array_values(array_unique(array_map('intval', $calfIds)));
        if ($ids === []) {
            return [];
        }

        $sires = [];
        foreach (DB::table('caravan_lineage')->whereIn('caravan_id', $ids)->get(['caravan_id', 'father_id', 'semen_sire_id']) as $row) {
            $sires[(int) $row->caravan_id] = [
                'caravan' => $row->father_id !== null ? (int) $row->father_id : null,
                'semen' => $row->semen_sire_id !== null ? (int) $row->semen_sire_id : null,
            ];
        }

        return $sires;
    }

    public function childrenOfSemenSire(int $semenSireId): array
    {
        return DB::table('caravan_lineage')
            ->where('semen_sire_id', $semenSireId)
            ->pluck('caravan_id')
            ->map(fn ($id): int => (int) $id)
            ->values()
            ->all();
    }

    /**
     * @param list<int> $caravanIds
     * @return array<int, array<int, int>> caravan id => breed key (0 = unknown) => share
     */
    private function sharesOf(array $caravanIds): array
    {
        $shares = [];
        foreach (DB::table('caravan_breed_shares')->whereIn('caravan_id', $caravanIds)->get(['caravan_id', 'breed_id', 'share']) as $row) {
            $key = $row->breed_id !== null ? (int) $row->breed_id : BreedComposition::UNKNOWN;
            $shares[(int) $row->caravan_id][$key] = (int) $row->share;
        }

        return $shares;
    }

    /** What a breed implies on its own (2.1, steps 2 to 4). */
    private function implicit(?int $breedId, bool $isCrossbred): ?BreedComposition
    {
        return match (true) {
            $breedId === null => null,
            $isCrossbred => BreedComposition::unknownCross(),
            default => BreedComposition::ofBreed($breedId),
        };
    }

    private function isImplicit(BreedComposition $composition, ?int $breedId): bool
    {
        if ($breedId === null) {
            return false;
        }
        $isCrossbred = (bool) DB::table('breeds')->where('id', $breedId)->value('is_crossbred');

        return $composition->equals($this->implicit($breedId, $isCrossbred));
    }
}

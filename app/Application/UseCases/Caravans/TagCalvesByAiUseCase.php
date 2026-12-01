<?php

declare(strict_types=1);

namespace App\Application\UseCases\Caravans;

use App\Application\DTOs\Caravans\TagCalvesByAiDTO;
use App\Application\DTOs\Caravans\TagCalvesDTO;
use App\Core\Exceptions\TagCalvesException;
use App\Core\Interfaces\ICalvingProgressRepository;
use App\Core\Services\CaravanTagMatcher;
use App\Core\ValueObjects\CaravanTagMatch;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * "Caravanear crías" from an AI client, checked first.
 *
 * A calf without tag has no name of its own: it is told by its mother's tag as the user said it
 * (the number alone is enough), among the mothers of the calves still untagged; a mother with more
 * than one such calf needs the sex said. Then the tags go through "Caravanear crías", the same
 * rules as the screen; checking (`dryRun`) runs it inside a transaction that is rolled back.
 */
final class TagCalvesByAiUseCase
{
    public const NOT_FOUND = 'NOT_FOUND';
    public const AMBIGUOUS = 'AMBIGUOUS';
    public const NUMBER_TO_CONFIRM = 'NUMBER_TO_CONFIRM';
    public const WHICH_CALF = 'WHICH_CALF';
    public const DUPLICATE = 'DUPLICATE';
    public const REJECTED = 'REJECTED';

    public function __construct(
        private readonly ICalvingProgressRepository $progress,
        private readonly TagCalvesUseCase $tagCalves,
    ) {
    }

    /**
     * @return array{dry_run: bool, recorded: bool, tagged_at: string, results: list<array<string, mixed>>, problems: list<array<string, mixed>>, remaining: list<array{batch_name: string, untagged_calves: int}>}
     */
    public function __invoke(TagCalvesByAiDTO $dto): array
    {
        $untagged = $this->progress->untaggedCalves($dto->companyId, null);
        ['resolved' => $resolved, 'problems' => $problems] = $this->resolve($dto, $untagged);

        if ((!$dto->dryRun && $problems !== []) || $resolved === []) {
            return $this->answer($dto, $dto->dryRun ? $resolved : [], $problems, [], false);
        }

        $remaining = [];
        DB::beginTransaction();
        try {
            try {
                ($this->tagCalves)(new TagCalvesDTO(
                    $dto->taggedAt,
                    array_map(static fn (array $r): array => ['caravan_id' => $r['calf']['calf_id'], 'identification' => $r['item']['tag']], $resolved)
                ));
                $remaining = $this->remaining($dto->companyId, $resolved);
            } catch (TagCalvesException $e) {
                array_push($problems, ...$this->rowProblems($e, $resolved));
            }

            $commit = !$dto->dryRun && $problems === [];
            $commit ? DB::commit() : DB::rollBack();
        } catch (Throwable $e) {
            DB::rollBack();
            throw $e;
        }

        return $this->answer($dto, $dto->dryRun || $commit ? $resolved : [], $problems, $remaining, $commit);
    }

    /**
     * @param list<array<string, mixed>> $untagged
     * @return array{resolved: list<array{item: array<string, mixed>, calf: array<string, mixed>, match: string}>, problems: list<array<string, mixed>>}
     */
    private function resolve(TagCalvesByAiDTO $dto, array $untagged): array
    {
        $calvesByMother = [];
        foreach ($untagged as $calf) {
            if ($calf['mother_identification'] !== null) {
                $calvesByMother[$calf['mother_identification']][] = $calf;
            }
        }
        $mothers = array_map(static fn (string $tag, array $calves): array => [
            'identification' => $tag,
            'batch_name' => $calves[0]['batch_name'],
        ], array_keys($calvesByMother), $calvesByMother);

        $resolved = [];
        $problems = [];
        $taken = [];
        foreach ($dto->items as $item) {
            $said = $item['mother'];
            $match = CaravanTagMatcher::match($said, $mothers);

            if (!$match->isFound()) {
                $problems[] = $match->kind === CaravanTagMatch::AMBIGUOUS
                    ? $this->problem($said, self::AMBIGUOUS, sprintf('«%s» coincide con varias madres de crías sin caravana: %s. ¿Cuál es?', $said, $this->tags($match->options)), $match->options)
                    : $this->problem($said, self::NOT_FOUND, "«{$said}» no es madre de ninguna cría sin caravana." . ($match->options !== [] ? ' ¿Quisiste decir ' . $this->tags($match->options) . '?' : ''), $match->options);
                continue;
            }

            $mother = (string) $match->match['identification'];
            if ($match->kind === CaravanTagMatch::NUMBER && !$dto->dryRun) {
                $problems[] = $this->problem($said, self::NUMBER_TO_CONFIRM, sprintf('«%s» sería %s: confirmalo con el usuario y mandá la caravana completa.', $said, $mother), [$match->match]);
                continue;
            }

            $calves = array_values(array_filter(
                $calvesByMother[$mother],
                static fn (array $c): bool => !isset($taken[$c['calf_id']]) && ($item['sex'] === null || $c['sex'] === $item['sex'])
            ));
            if (count($calves) !== 1) {
                $problems[] = $calves === []
                    ? $this->problem($said, self::DUPLICATE, "La cría de {$mother}" . ($item['sex'] !== null ? ($item['sex'] === 'M' ? ' (macho)' : ' (hembra)') : '') . ' ya está en esta carga o no es de ese sexo.')
                    : $this->problem($said, self::WHICH_CALF, "{$mother} tiene " . count($calves) . ' crías sin caravana: decí si es la del macho o la de la hembra.');
                continue;
            }
            $taken[$calves[0]['calf_id']] = true;

            $resolved[] = ['item' => $item, 'calf' => $calves[0], 'match' => $match->kind];
        }

        return ['resolved' => $resolved, 'problems' => $problems];
    }

    /**
     * Calves still untagged in the batches touched, as they would be after this load.
     *
     * @param list<array{item: array<string, mixed>, calf: array<string, mixed>, match: string}> $resolved
     * @return list<array{batch_name: string, untagged_calves: int}>
     */
    private function remaining(int $companyId, array $resolved): array
    {
        $batches = array_values(array_unique(array_filter(array_map(static fn (array $r): ?int => $r['calf']['batch_id'], $resolved))));
        $left = [];
        foreach ($batches as $batchId) {
            $calves = $this->progress->untaggedCalves($companyId, $batchId);
            $name = null;
            foreach ($resolved as $r) {
                if ($r['calf']['batch_id'] === $batchId) {
                    $name = (string) $r['calf']['batch_name'];
                }
            }
            $left[] = ['batch_name' => $name ?? 'Sin lote', 'untagged_calves' => count($calves)];
        }

        return $left;
    }

    /**
     * @param list<array{item: array<string, mixed>, calf: array<string, mixed>, match: string}> $resolved
     * @return list<array<string, mixed>>
     */
    private function rowProblems(TagCalvesException $e, array $resolved): array
    {
        $problems = [];
        foreach ($e->getErrors() as $field => $messages) {
            $index = preg_match('/^items\.(\d+)\./', (string) $field, $m) === 1 ? (int) $m[1] : null;
            $said = $index !== null && isset($resolved[$index]) ? (string) $resolved[$index]['item']['mother'] : '-';
            foreach ($messages as $message) {
                $problems[] = $this->problem($said, self::REJECTED, (string) $message);
            }
        }

        return $problems;
    }

    /**
     * @param list<array{item: array<string, mixed>, calf: array<string, mixed>, match: string}> $resolved
     * @param list<array<string, mixed>> $problems
     * @param list<array{batch_name: string, untagged_calves: int}> $remaining
     * @return array{dry_run: bool, recorded: bool, tagged_at: string, results: list<array<string, mixed>>, problems: list<array<string, mixed>>, remaining: list<array{batch_name: string, untagged_calves: int}>}
     */
    private function answer(TagCalvesByAiDTO $dto, array $resolved, array $problems, array $remaining, bool $recorded): array
    {
        return [
            'dry_run' => $dto->dryRun,
            'recorded' => $recorded,
            'tagged_at' => $dto->taggedAt,
            'results' => array_map(static fn (array $r): array => [
                'said' => $r['item']['mother'],
                'match' => $r['match'],
                'mother_identification' => $r['calf']['mother_identification'],
                'calf_id' => $r['calf']['calf_id'],
                'calf_label' => $r['calf']['label'],
                'calf_sex' => $r['calf']['sex'],
                'birth_date' => $r['calf']['birth_date'],
                'batch_name' => $r['calf']['batch_name'],
                'tag' => $r['item']['tag'],
            ], $resolved),
            'problems' => $problems,
            'remaining' => $remaining,
        ];
    }

    /**
     * @param list<array<string, mixed>> $options
     * @return array{said: string, kind: string, message: string, options: list<array{identification: string, batch_name: ?string}>}
     */
    private function problem(string $said, string $kind, string $message, array $options = []): array
    {
        return [
            'said' => $said,
            'kind' => $kind,
            'message' => $message,
            'options' => array_map(static fn (array $o): array => [
                'identification' => (string) $o['identification'],
                'batch_name' => $o['batch_name'] ?? null,
            ], $options),
        ];
    }

    /** @param list<array<string, mixed>> $options */
    private function tags(array $options): string
    {
        return implode(', ', array_map(static fn (array $o): string => (string) $o['identification'], $options));
    }
}

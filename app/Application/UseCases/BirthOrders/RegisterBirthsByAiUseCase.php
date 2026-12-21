<?php

declare(strict_types=1);

namespace App\Application\UseCases\BirthOrders;

use App\Application\DTOs\BirthOrders\BirthFieldData;
use App\Application\DTOs\BirthOrders\EmitBirthOrderDTO;
use App\Application\DTOs\BirthOrders\RegisterBirthsByAiDTO;
use App\Core\Enums\AnimalSex;
use App\Core\Exceptions\BirthOrderDomainException;
use App\Core\Exceptions\DomainException;
use App\Core\Exceptions\Par01ValidationException;
use App\Core\Interfaces\ICaravanRepository;
use App\Core\Services\CaravanTagMatcher;
use App\Core\ValueObjects\CaravanNumber;
use App\Core\ValueObjects\CaravanTagMatch;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Calvings dictated to an AI client, checked first.
 *
 * Each mother is told by her tag as the user said it (the number alone is enough) among the
 * pregnant females; then the calvings run through "Registrar partos", the same path as the screen
 * and the PAR-01 sheet: each one goes to the birth order of its calving season (its service order),
 * which the season's first calving opens with every female still pregnant in it. Checking (`dryRun`) runs all of it inside a transaction that is rolled back, so
 * the user sees the warnings (a calving far from the due date, a calf without tag) before saying
 * yes. Recording commits only when nothing is in doubt: all or nothing.
 */
final class RegisterBirthsByAiUseCase
{
    public const NOT_FOUND = 'NOT_FOUND';
    public const AMBIGUOUS = 'AMBIGUOUS';
    public const NUMBER_TO_CONFIRM = 'NUMBER_TO_CONFIRM';
    public const DUPLICATE = 'DUPLICATE';
    public const FATHER_NOT_FOUND = 'FATHER_NOT_FOUND';
    public const REJECTED = 'REJECTED';

    public function __construct(
        private readonly ICaravanRepository $caravans,
        private readonly RegisterBirthsUseCase $register,
    ) {
    }

    /**
     * @return array{dry_run: bool, recorded: bool, round_date: string, results: list<array<string, mixed>>, problems: list<array<string, mixed>>, warnings: list<array<string, mixed>>, orders: list<array<string, mixed>>, totals: array<string, int>}
     */
    public function __invoke(RegisterBirthsByAiDTO $dto): array
    {
        ['resolved' => $resolved, 'problems' => $problems] = $this->resolve($dto);

        // Recording takes only a dictation the user already confirmed: a doubt stops it before any write.
        if ((!$dto->dryRun && $problems !== []) || $resolved === []) {
            return $this->answer($dto, $dto->dryRun ? $resolved : [], $problems, [], [], false);
        }

        $fieldData = [];
        foreach ($resolved as $item) {
            $row = $item['row'];
            $fieldData[$item['candidate']['caravan_id']] = new BirthFieldData(
                outcome: $row['outcome'],
                calfIdentification: $row['calf_tag'],
                calfSex: $row['calf_sex'],
                calfWeight: $row['calf_weight'],
                fatherId: $item['father_id'],
                birthDate: $row['birth_date'] ?? $dto->roundDate,
                observations: $row['observations'],
                calfBreedName: $row['calf_breed'],
                calfColorName: $row['calf_color'],
                calfNotWeighed: $dto->notWeighedRest && $row['calf_weight'] === null,
            );
        }

        $emit = new EmitBirthOrderDTO(
            companyId: $dto->companyId,
            requestedByUserId: $dto->userId,
            periodStart: $dto->roundDate,
            periodEnd: $dto->roundDate,
            responsable: null,
            observations: null,
            motherIds: array_keys($fieldData),
            issue: true
        );

        $registered = [];
        $states = [];
        DB::beginTransaction();
        try {
            try {
                $registered = ($this->register)($emit, $fieldData, $dto->weighingIncident);
                $states = $this->motherStates($resolved);
            } catch (Par01ValidationException $e) {
                array_push($problems, ...$this->sheetProblems($e, $resolved));
            } catch (BirthOrderDomainException | DomainException $e) {
                $problems[] = $this->problem('-', self::REJECTED, $e->getMessage());
            }

            $commit = !$dto->dryRun && $problems === [];
            $commit ? DB::commit() : DB::rollBack();
        } catch (Throwable $e) {
            DB::rollBack();
            throw $e;
        }

        $orders = array_map(static fn (array $entry): array => [
            'order_id' => $entry['order']->getId(),
            'code' => $entry['order']->getCode(),
            'created' => $entry['created'],
            'status' => $entry['order']->getStatus()->value,
            'resolved' => $entry['order']->resolvedCount(),
            'head_count' => count($entry['order']->getAnimals()),
        ], $registered);
        $warnings = $this->warnings($registered, $resolved);
        $breedProposals = [];
        foreach ($registered as $entry) {
            foreach ($entry['result']['breed_proposals'] ?? [] as $proposal) {
                $breedProposals[(string) $proposal['mother']] = $proposal['text'] ?? 'Sin raza: ' . mb_strtolower((string) $proposal['reason_label']);
            }
        }

        return $this->answer($dto, $dto->dryRun || $commit ? $resolved : [], $problems, $warnings, $orders, $commit, $registered, $states, $breedProposals);
    }

    /**
     * How each mother whose calf was born dead or died at foot is left, read once the calvings are
     * written (also in a check, before its rollback): "Recién parida sin cría" with milk for 20 days.
     *
     * @param list<array{row: array<string, mixed>, candidate: array<string, mixed>, match: string, father_id: ?int}> $resolved
     * @return array<int, array{state: string, milk_until: ?string}>
     */
    private function motherStates(array $resolved): array
    {
        $states = [];
        foreach ($resolved as $item) {
            if (!in_array($item['row']['outcome'], ['STILLBORN', 'PERINATAL_DEATH'], true)) {
                continue;
            }
            $id = (int) $item['candidate']['caravan_id'];
            $mother = $this->caravans->findById($id);
            if ($mother !== null) {
                $states[$id] = [
                    'state' => $mother->getPhysiologicalState()->label(),
                    'milk_until' => $mother->calfLossMilkUntil(),
                ];
            }
        }

        return $states;
    }

    /**
     * Each dictated calving to its mother (and the sire, when the user named one), or a problem.
     *
     * @return array{resolved: list<array{row: array<string, mixed>, candidate: array<string, mixed>, match: string, father_id: ?int}>, problems: list<array<string, mixed>>}
     */
    private function resolve(RegisterBirthsByAiDTO $dto): array
    {
        $candidates = $this->caravans->findGestatingTagCandidates($dto->companyId);
        $resolved = [];
        $problems = [];
        $seen = [];

        foreach ($dto->births as $row) {
            $said = $row['tag'];
            $match = CaravanTagMatcher::match($said, $candidates);

            if (!$match->isFound()) {
                $problems[] = $match->kind === CaravanTagMatch::AMBIGUOUS
                    ? $this->problem($said, self::AMBIGUOUS, sprintf('«%s» coincide con %d hembras preñadas: %s. ¿Cuál es?', $said, $match->optionCount, $this->tags($match->options)), $match->options)
                    : $this->problem($said, self::NOT_FOUND, "«{$said}» no es una hembra preñada." . ($match->options !== [] ? ' ¿Quisiste decir ' . $this->tags($match->options) . '?' : ''), $match->options);
                continue;
            }

            $candidate = $match->match;
            if ($match->kind === CaravanTagMatch::NUMBER && !$dto->dryRun) {
                $problems[] = $this->problem($said, self::NUMBER_TO_CONFIRM, sprintf('«%s» sería %s: confirmalo con el usuario y mandá la caravana completa.', $said, $candidate['identification']), [$candidate]);
                continue;
            }

            if (isset($seen[$candidate['caravan_id']])) {
                $problems[] = $this->problem($said, self::DUPLICATE, sprintf('%s aparece dos veces: un parto por vientre.', $candidate['identification']), [$candidate]);
                continue;
            }
            $seen[$candidate['caravan_id']] = true;

            $fatherId = null;
            if (($row['father'] ?? null) !== null) {
                $fatherId = $this->fatherId($row['father']);
                if ($fatherId === null) {
                    $problems[] = $this->problem($said, self::FATHER_NOT_FOUND, "No encontré el macho «{$row['father']}» que dijiste como padre de la cría de {$candidate['identification']}.");
                    continue;
                }
            }

            $resolved[] = ['row' => $row, 'candidate' => $candidate, 'match' => $match->kind, 'father_id' => $fatherId];
        }

        return ['resolved' => $resolved, 'problems' => $problems];
    }

    private function fatherId(string $tag): ?int
    {
        try {
            $father = $this->caravans->findByIdentification(new CaravanNumber($tag));
        } catch (DomainException) {
            return null;
        }

        // A female or another company's animal is not a sire to pick; the sheet's rules judge the rest.
        return $father !== null && $father->getSex() === AnimalSex::MALE ? $father->getId() : null;
    }

    /**
     * The sheet's row errors, told by the tag the user said.
     *
     * @param list<array{row: array<string, mixed>, candidate: array<string, mixed>, match: string, father_id: ?int}> $resolved
     * @return list<array<string, mixed>>
     */
    private function sheetProblems(Par01ValidationException $e, array $resolved): array
    {
        $saidByTag = [];
        foreach ($resolved as $item) {
            $saidByTag[strtoupper((string) $item['candidate']['identification'])] = $item['row']['tag'];
        }

        $problems = [];
        foreach ($e->getRowErrors() as $rowError) {
            $said = $saidByTag[strtoupper((string) $rowError['caravana_madre'])] ?? (string) $rowError['caravana_madre'];
            foreach ($rowError['errors'] as $error) {
                $problems[] = $this->problem($said, (string) $error['code'], (string) $error['message']);
            }
        }
        foreach ($e->getHeaderErrors() as $error) {
            $problems[] = $this->problem('-', (string) ($error['code'] ?? self::REJECTED), (string) ($error['message'] ?? ''));
        }

        return $problems;
    }

    /**
     * The registration's warnings, each with the mother it is about.
     *
     * @param list<array{order: mixed, result: array<string, mixed>, created: bool}> $registered
     * @param list<array{row: array<string, mixed>, candidate: array<string, mixed>, match: string, father_id: ?int}> $resolved
     * @return list<array{identification: ?string, code: string, message: string}>
     */
    private function warnings(array $registered, array $resolved): array
    {
        $tags = array_map(static fn (array $i): string => (string) $i['candidate']['identification'], $resolved);
        $warnings = [];
        foreach ($registered as $entry) {
            foreach ($entry['result']['warnings'] ?? [] as $warning) {
                $message = (string) $warning['message'];
                $about = null;
                foreach ($tags as $tag) {
                    if (str_contains($message, "'{$tag}'")) {
                        $about = $tag;
                        break;
                    }
                }
                $warnings[] = ['identification' => $about, 'code' => (string) $warning['code'], 'message' => $message];
            }
        }

        return $warnings;
    }

    /**
     * @param list<array{row: array<string, mixed>, candidate: array<string, mixed>, match: string, father_id: ?int}> $resolved
     * @param list<array<string, mixed>> $problems
     * @param list<array<string, mixed>> $warnings
     * @param list<array<string, mixed>> $orders
     * @param list<array{order: mixed, result: array<string, mixed>, created: bool}> $registered
     * @param array<int, array{state: string, milk_until: ?string}> $states
     * @param array<string, string> $breedProposals the breed each calf takes from its parents, by mother tag (3.2)
     * @return array{dry_run: bool, recorded: bool, round_date: string, results: list<array<string, mixed>>, problems: list<array<string, mixed>>, warnings: list<array<string, mixed>>, orders: list<array<string, mixed>>, totals: array<string, int>}
     */
    private function answer(RegisterBirthsByAiDTO $dto, array $resolved, array $problems, array $warnings, array $orders, bool $recorded, array $registered = [], array $states = [], array $breedProposals = []): array
    {
        $results = array_map(static fn (array $item): array => [
            'said' => $item['row']['tag'],
            'match' => $item['match'],
            'caravan_id' => (int) $item['candidate']['caravan_id'],
            'identification' => (string) $item['candidate']['identification'],
            'batch_name' => $item['candidate']['batch_name'],
            'due_date' => $item['candidate']['due_date'],
            'outcome' => $item['row']['outcome'],
            'birth_date' => $item['row']['birth_date'] ?? $dto->roundDate,
            'calf_sex' => $item['row']['calf_sex'],
            'calf_weight' => $item['row']['calf_weight'],
            // A live calf without weight, weighed later (declared by the user).
            'not_weighed' => $dto->notWeighedRest && $item['row']['outcome'] === 'LIVE' && $item['row']['calf_weight'] === null,
            'calf_breed' => $item['row']['calf_breed'],
            'calf_breed_proposal' => $breedProposals[(string) $item['candidate']['identification']] ?? null,
            'calf_color' => $item['row']['calf_color'],
            'calf_tag' => $item['row']['calf_tag'],
            'father' => $item['row']['father'],
            // How the mother is left when she lost her calf (a possible nurse cow until milk_until).
            'state' => $states[(int) $item['candidate']['caravan_id']]['state'] ?? null,
            'milk_until' => $states[(int) $item['candidate']['caravan_id']]['milk_until'] ?? null,
        ], $resolved);

        $count = static fn (string $outcome): int => count(array_filter($results, static fn (array $r): bool => $r['outcome'] === $outcome));
        $sum = static fn (string $key): int => array_sum(array_map(static fn (array $e): int => (int) ($e['result'][$key] ?? 0), $registered));

        return [
            'dry_run' => $dto->dryRun,
            'recorded' => $recorded,
            'round_date' => $dto->roundDate,
            'results' => $results,
            'problems' => $problems,
            'warnings' => $warnings,
            'orders' => $orders,
            'totals' => [
                'births' => count($results),
                'live' => $count('LIVE'),
                'stillborn' => $count('STILLBORN'),
                'perinatal_death' => $count('PERINATAL_DEATH'),
                'untagged_calves' => $sum('untagged_calves_count'),
            ],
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
            'options' => array_map(static fn (array $c): array => [
                'identification' => (string) $c['identification'],
                'batch_name' => $c['batch_name'] ?? null,
            ], $options),
        ];
    }

    /** @param list<array<string, mixed>> $candidates */
    private function tags(array $candidates): string
    {
        return implode(', ', array_map(static fn (array $c): string => (string) $c['identification'], $candidates));
    }
}

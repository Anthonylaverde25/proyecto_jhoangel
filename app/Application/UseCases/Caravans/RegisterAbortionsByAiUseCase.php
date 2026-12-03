<?php

declare(strict_types=1);

namespace App\Application\UseCases\Caravans;

use App\Application\DTOs\Caravans\RegisterAbortionDTO;
use App\Application\DTOs\Caravans\RegisterAbortionsByAiDTO;
use App\Core\Exceptions\DomainException;
use App\Core\Interfaces\ICaravanRepository;
use App\Core\Services\CaravanTagMatcher;
use App\Core\ValueObjects\CaravanTagMatch;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Abortions dictated to an AI client, checked first.
 *
 * Each female is told by her tag as the user said it among the pregnant ones; then each abortion
 * runs through the same use case as the screen. A vaquillona's "¿pasa a vaca?" is a decision the
 * user makes (it counts as her first calving): while it is not said it is asked, never assumed.
 * Checking (`dryRun`) runs everything inside a transaction that is rolled back.
 *
 * The months of pregnancy come from her due date. When it does not tell them, the check asks for
 * them (a late abortion leaves her with milk); if the user does not know, it is recorded anyway.
 */
final class RegisterAbortionsByAiUseCase
{
    public const NOT_FOUND = 'NOT_FOUND';
    public const AMBIGUOUS = 'AMBIGUOUS';
    public const NUMBER_TO_CONFIRM = 'NUMBER_TO_CONFIRM';
    public const DUPLICATE = 'DUPLICATE';
    public const BECOMES_COW_MISSING = 'BECOMES_COW_MISSING';
    /** Only while checking: her due date does not tell how many months she had. Never blocks. */
    public const MONTHS_UNKNOWN = 'MONTHS_UNKNOWN';
    public const REJECTED = 'REJECTED';

    private const HEIFER = 'VAQUILLONA';

    public function __construct(
        private readonly ICaravanRepository $caravans,
        private readonly RegisterAbortionUseCase $registerAbortion,
    ) {
    }

    /**
     * @return array{dry_run: bool, recorded: bool, aborted_on: string, results: list<array<string, mixed>>, problems: list<array<string, mixed>>}
     */
    public function __invoke(RegisterAbortionsByAiDTO $dto): array
    {
        ['resolved' => $resolved, 'problems' => $problems] = $this->resolve($dto);

        if ((!$dto->dryRun && $problems !== []) || $resolved === []) {
            return $this->answer($dto, $dto->dryRun ? $resolved : [], $problems, false);
        }

        $states = [];
        DB::beginTransaction();
        try {
            foreach ($resolved as $item) {
                try {
                    $saved = DB::transaction(fn () => ($this->registerAbortion)(new RegisterAbortionDTO(
                        caravanId: (int) $item['candidate']['caravan_id'],
                        companyId: $dto->companyId,
                        userId: $dto->userId,
                        abortedOn: $item['row']['aborted_on'] ?? $dto->abortedOn,
                        notes: $item['row']['notes'],
                        becomesCow: $item['row']['becomes_cow'] === true,
                        gestationMonths: $item['row']['gestation_months'] ?? null
                    )));
                    $states[(int) $item['candidate']['caravan_id']] = [
                        'state' => $saved->getPhysiologicalState()->label(),
                        'milk_until' => $saved->calfLossMilkUntil(),
                        'gestation_months' => $saved->latestCalfLoss()?->getLossGestationMonths(),
                    ];
                } catch (DomainException $e) {
                    $problems[] = $this->problem($item['row']['tag'], self::REJECTED, $e->getMessage());
                }
            }

            $commit = !$dto->dryRun && $problems === [];
            $commit ? DB::commit() : DB::rollBack();
        } catch (Throwable $e) {
            DB::rollBack();
            throw $e;
        }

        return $this->answer($dto, $dto->dryRun || $commit ? $resolved : [], $problems, $commit, $states);
    }

    /**
     * @return array{resolved: list<array{row: array<string, mixed>, candidate: array<string, mixed>, match: string}>, problems: list<array<string, mixed>>}
     */
    private function resolve(RegisterAbortionsByAiDTO $dto): array
    {
        $candidates = $this->caravans->findGestatingTagCandidates($dto->companyId);
        $resolved = [];
        $problems = [];
        $seen = [];

        foreach ($dto->abortions as $row) {
            $said = $row['tag'];
            $match = CaravanTagMatcher::match($said, $candidates);

            if (!$match->isFound()) {
                $problems[] = $match->kind === CaravanTagMatch::AMBIGUOUS
                    ? $this->problem($said, self::AMBIGUOUS, sprintf('«%s» coincide con varias hembras preñadas: %s. ¿Cuál es?', $said, $this->tags($match->options)), $match->options)
                    : $this->problem($said, self::NOT_FOUND, "«{$said}» no es una hembra preñada." . ($match->options !== [] ? ' ¿Quisiste decir ' . $this->tags($match->options) . '?' : ''), $match->options);
                continue;
            }

            $candidate = $match->match;
            if ($match->kind === CaravanTagMatch::NUMBER && !$dto->dryRun) {
                $problems[] = $this->problem($said, self::NUMBER_TO_CONFIRM, sprintf('«%s» sería %s: confirmalo con el usuario y mandá la caravana completa.', $said, $candidate['identification']), [$candidate]);
                continue;
            }
            if (isset($seen[$candidate['caravan_id']])) {
                $problems[] = $this->problem($said, self::DUPLICATE, "{$candidate['identification']} aparece dos veces.", [$candidate]);
                continue;
            }
            $seen[$candidate['caravan_id']] = true;

            $isHeifer = strtoupper((string) $candidate['category_code']) === self::HEIFER;
            if ($isHeifer && $row['becomes_cow'] === null) {
                $problems[] = $this->problem($said, self::BECOMES_COW_MISSING, "{$candidate['identification']} es vaquillona: ¿pasa a vaca con este aborto o sigue vaquillona? Lo decide el usuario.");
            }

            if ($dto->dryRun && ($row['gestation_months'] ?? null) === null && $candidate['due_date'] === null) {
                $problems[] = $this->problem($said, self::MONTHS_UNKNOWN, "No sé de cuántos meses estaba {$candidate['identification']}: preguntáselo al usuario (desde los 7 meses queda con leche, posible nodriza). Si no lo sabe, se registra igual.");
            }

            $resolved[] = ['row' => $row, 'candidate' => $candidate, 'match' => $match->kind];
        }

        return ['resolved' => $resolved, 'problems' => $problems];
    }

    /**
     * @param list<array{row: array<string, mixed>, candidate: array<string, mixed>, match: string}> $resolved
     * @param list<array<string, mixed>> $problems
     * @param array<int, array{state: string, milk_until: ?string, gestation_months: ?float}> $states
     * @return array{dry_run: bool, recorded: bool, aborted_on: string, results: list<array<string, mixed>>, problems: list<array<string, mixed>>}
     */
    private function answer(RegisterAbortionsByAiDTO $dto, array $resolved, array $problems, bool $recorded, array $states = []): array
    {
        return [
            'dry_run' => $dto->dryRun,
            'recorded' => $recorded,
            'aborted_on' => $dto->abortedOn,
            'results' => array_map(static fn (array $item): array => [
                'said' => $item['row']['tag'],
                'match' => $item['match'],
                'caravan_id' => (int) $item['candidate']['caravan_id'],
                'identification' => (string) $item['candidate']['identification'],
                'batch_name' => $item['candidate']['batch_name'],
                'category_name' => $item['candidate']['category_name'],
                'is_heifer' => strtoupper((string) $item['candidate']['category_code']) === self::HEIFER,
                'due_date' => $item['candidate']['due_date'],
                'aborted_on' => $item['row']['aborted_on'] ?? $dto->abortedOn,
                'becomes_cow' => $item['row']['becomes_cow'],
                'notes' => $item['row']['notes'],
                // How she is left: "Recién parida sin cría" until milk_until after a late abortion.
                'gestation_months' => $states[(int) $item['candidate']['caravan_id']]['gestation_months'] ?? null,
                'state' => $states[(int) $item['candidate']['caravan_id']]['state'] ?? null,
                'milk_until' => $states[(int) $item['candidate']['caravan_id']]['milk_until'] ?? null,
            ], $resolved),
            'problems' => $problems,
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

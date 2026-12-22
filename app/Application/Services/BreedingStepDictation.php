<?php

declare(strict_types=1);

namespace App\Application\Services;

use App\Application\DTOs\Batches\PassToBreedingDTO;
use App\Core\Enums\BreedingStepAnswer;
use App\Core\Exceptions\BreedingStepException;
use App\Core\Services\CaravanTagMatcher;
use App\Core\ValueObjects\CaravanTagMatch;

/**
 * What the user told an AI client about the pregnant females of each Recría batch, turned into the
 * answers of the screen. The ones that pass, or the ones that do not, come by tag as said; what is
 * not said stays missing, never filled in.
 *
 * @phpstan-type Said array{batch_id: int, answer: ?string, target_batch_id: ?int, new_batch_name: ?string, caravans: list<string>, except: list<string>, rest: ?string, to_replacement: ?bool}
 */
final class BreedingStepDictation
{
    /**
     * @param list<array<string, mixed>> $questions what BreedingStepReview asks
     * @param list<Said> $said
     * @param bool $dryRun checking accepts the number alone; recording asks for the full tag
     * @return array{steps: array<int, PassToBreedingDTO>, problems: list<array{said: ?string, message: string}>}
     */
    public function resolve(array $questions, array $said, bool $dryRun): array
    {
        $byBatch = array_column($questions, null, 'batch_id');
        $steps = [];
        $problems = [];
        foreach ($said as $row) {
            $question = $byBatch[$row['batch_id']] ?? null;
            if ($question === null) {
                $problems[] = ['said' => null, 'message' => 'Ese lote no tiene preñadas para pasar a Cría en este momento.'];
                continue;
            }
            $females = array_map(
                static fn (array $f): array => ['identification' => (string) $f['identification'], 'id' => (int) $f['caravan_id']],
                $question['females']
            );
            [$passing, $wrong] = $this->ids($row['caravans'], $females, $question['batch_name'], $dryRun);
            [$staying, $alsoWrong] = $this->ids($row['except'], $females, $question['batch_name'], $dryRun);
            array_push($problems, ...$wrong, ...$alsoWrong);

            $ids = match (true) {
                $passing !== [] => array_values(array_diff($passing, $staying)),
                $staying !== [] => array_values(array_diff(array_column($females, 'id'), $staying)),
                default => null,
            };
            $steps[$row['batch_id']] = new PassToBreedingDTO(
                batchId: $row['batch_id'],
                answer: BreedingStepAnswer::tryFrom((string) $row['answer']),
                targetBatchId: $row['target_batch_id'],
                newBatchName: $row['new_batch_name'],
                caravanIds: $ids,
                rest: BreedingStepAnswer::tryFrom((string) $row['rest']),
                toReplacement: $row['to_replacement'],
            );
        }

        return ['steps' => $steps, 'problems' => $problems];
    }

    /**
     * Each question with what is still to be answered in it: the field and what to ask.
     *
     * @param list<array<string, mixed>> $questions
     * @param array<int, PassToBreedingDTO> $steps
     * @return list<array<string, mixed>>
     */
    public function pending(array $questions, array $steps, ?BreedingStepException $refused = null): array
    {
        return array_map(static function (array $question) use ($steps, $refused): array {
            $batchId = (int) $question['batch_id'];
            $missing = [];
            foreach ($refused?->getErrors() ?? [] as $key => $messages) {
                if (str_starts_with((string) $key, "breeding_steps.{$batchId}.")) {
                    $missing[substr((string) $key, strlen("breeding_steps.{$batchId}."))] = ((array) $messages)[0];
                }
            }
            if (($steps[$batchId] ?? null)?->answer === null) {
                $missing = ['answer' => "Decí cómo pasan a Cría las preñadas de {$question['batch_name']}."];
            }

            return ['missing' => $missing === [] ? null : $missing] + $question;
        }, $questions);
    }

    /**
     * @param list<string> $tags
     * @param list<array{identification: string, id: int}> $females
     * @return array{0: list<int>, 1: list<array{said: string, message: string}>}
     */
    private function ids(array $tags, array $females, string $batchName, bool $dryRun): array
    {
        $ids = [];
        $problems = [];
        foreach ($tags as $tag) {
            $match = CaravanTagMatcher::match($tag, $females);
            $options = implode(', ', array_column($match->options, 'identification'));
            $problem = match (true) {
                $match->kind === CaravanTagMatch::AMBIGUOUS => "«{$tag}» coincide con varias preñadas: {$options}. ¿Cuál es?",
                !$match->isFound() => "«{$tag}» no es una de las preñadas de {$batchName}." . ($options !== '' ? " ¿Quisiste decir {$options}?" : ''),
                $match->kind === CaravanTagMatch::NUMBER && !$dryRun => "«{$tag}» sería {$match->match['identification']}: confirmalo y mandá la caravana completa.",
                default => null,
            };
            if ($problem !== null) {
                $problems[] = ['said' => $tag, 'message' => $problem];
                continue;
            }
            $ids[] = (int) $match->match['id'];
        }

        return [array_values(array_unique($ids)), $problems];
    }
}

<?php

declare(strict_types=1);

namespace App\Application\UseCases\Batches;

use App\Application\Services\BreedingStepDictation;
use App\Application\Services\BreedingStepReview;
use App\Core\Exceptions\BreedingStepException;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * «Pasar a Cría» dictated to an AI client. It goes through the step of the screen, so every rule
 * holds; here the animals come by tag and what the user did not say comes back as a question.
 * Checking (`dry_run`) does the same and leaves nothing.
 */
final class PassBatchToBreedingByAiUseCase
{
    public function __construct(
        private readonly BreedingStepReview $review,
        private readonly BreedingStepDictation $dictation,
        private readonly PassBatchToBreedingUseCase $pass,
    ) {
    }

    /**
     * @param array{batch_id: int, answer: ?string, target_batch_id: ?int, new_batch_name: ?string, caravans: list<string>, except: list<string>, rest: ?string, to_replacement: ?bool} $said
     * @return array{dry_run: bool, recorded: bool, ready: bool, date: string, question: array<string, mixed>, problems: list<array{said: ?string, message: string}>, step: ?array<string, mixed>}
     *
     * @throws BreedingStepException the batch has nobody to pass
     */
    public function __invoke(array $said, string $date, string $today, bool $dryRun, int $companyId, ?int $userId): array
    {
        $question = $this->review->questionForBatch($said['batch_id'], $companyId)
            ?? throw new BreedingStepException('Ese lote no tiene preñadas ni paridas para pasar a Cría. Las de un servicio en curso se deciden al cerrar su orden.');

        $dictated = $this->dictation->resolve([$question], [$said], $dryRun);
        [$asked] = $this->dictation->pending([$question], $dictated['steps']);
        $answer = ['dry_run' => $dryRun, 'recorded' => false, 'ready' => false, 'date' => $date, 'question' => $asked, 'problems' => $dictated['problems'], 'step' => null];
        if ($dictated['problems'] !== [] || $asked['missing'] !== null) {
            return $answer;
        }

        DB::beginTransaction();
        try {
            $step = ($this->pass)($dictated['steps'][$said['batch_id']], $date, $today, $companyId, $userId);
            $dryRun ? DB::rollBack() : DB::commit();
        } catch (BreedingStepException $e) {
            DB::rollBack();
            [$asked] = $this->dictation->pending([$question], $dictated['steps'], $e);

            // One thing more to answer, or a rule of the step told as it is.
            return ['question' => $asked, 'problems' => $asked['missing'] === null ? [['said' => null, 'message' => $e->getMessage()]] : []] + $answer;
        } catch (Throwable $e) {
            DB::rollBack();
            throw $e;
        }

        return ['ready' => true, 'recorded' => !$dryRun, 'step' => $step] + $answer;
    }
}

<?php

declare(strict_types=1);

namespace App\Http\Requests\Batches;

use App\Http\Requests\Concerns\ValidatesBreedingStep;
use Illuminate\Foundation\Http\FormRequest;

/** «Pasar a Cría» dictated to an AI client: the animals by tag, and `dry_run` to check first. */
class PassBatchToBreedingByAiRequest extends FormRequest
{
    use ValidatesBreedingStep;

    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['date' => 'nullable|date_format:Y-m-d', 'dry_run' => 'sometimes|boolean', ...$this->dictatedBreedingStepRules()];
    }

    /** @return array{batch_id: int, answer: ?string, target_batch_id: ?int, new_batch_name: ?string, caravans: list<string>, except: list<string>, rest: ?string, to_replacement: ?bool} */
    public function said(int $batchId): array
    {
        return $this->dictatedBreedingStep($this->validated(), $batchId);
    }

    public function day(): string
    {
        return (string) ($this->validated('date') ?? now()->toDateString());
    }

    public function dryRun(): bool
    {
        return (bool) $this->validated('dry_run', false);
    }
}

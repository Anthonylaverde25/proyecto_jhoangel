<?php

declare(strict_types=1);

namespace App\Http\Requests\Batches;

use App\Application\DTOs\Batches\PassToBreedingDTO;
use App\Http\Requests\Concerns\ValidatesBreedingStep;
use Illuminate\Foundation\Http\FormRequest;

/** «Pasar a Cría» from the batch. */
class PassBatchToBreedingRequest extends FormRequest
{
    use ValidatesBreedingStep;

    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['date' => 'nullable|date_format:Y-m-d', ...$this->breedingStepRules()];
    }

    public function toDto(int $batchId): PassToBreedingDTO
    {
        return PassToBreedingDTO::fromArray($this->validated(), $batchId);
    }

    public function day(): string
    {
        return (string) ($this->validated('date') ?? now()->toDateString());
    }
}

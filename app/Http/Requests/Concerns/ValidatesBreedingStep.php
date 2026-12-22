<?php

declare(strict_types=1);

namespace App\Http\Requests\Concerns;

use App\Core\Enums\BreedingStepAnswer;
use Illuminate\Validation\Rule;

/** The answer about the pregnant females of a Recría batch, at the closing and from the batch. */
trait ValidatesBreedingStep
{
    /** @return array<string, mixed> what is missing is told by the use case, that knows the batch */
    protected function breedingStepRules(string $prefix = ''): array
    {
        return [
            "{$prefix}answer" => ['nullable', Rule::enum(BreedingStepAnswer::class)],
            "{$prefix}target_batch_id" => 'nullable|integer|min:1',
            "{$prefix}new_batch_name" => 'nullable|string|max:255',
            "{$prefix}caravan_ids" => 'nullable|array',
            "{$prefix}caravan_ids.*" => 'integer|min:1',
            "{$prefix}rest" => ['nullable', Rule::enum(BreedingStepAnswer::class)->only([BreedingStepAnswer::FOR_SALE, BreedingStepAnswer::LATER])],
            "{$prefix}to_replacement" => 'nullable|boolean',
        ];
    }

    /** @return array<string, mixed> the same answer dictated to an AI client: the animals come by tag */
    protected function dictatedBreedingStepRules(string $prefix = ''): array
    {
        $rules = $this->breedingStepRules($prefix);
        unset($rules["{$prefix}caravan_ids"], $rules["{$prefix}caravan_ids.*"]);

        return $rules + [
            "{$prefix}caravans" => 'nullable|array|max:400',
            "{$prefix}caravans.*" => 'string|max:40',
            "{$prefix}except" => 'nullable|array|max:400',
            "{$prefix}except.*" => 'string|max:40',
        ];
    }

    /**
     * @param array<string, mixed> $row validated
     * @return array{batch_id: int, answer: ?string, target_batch_id: ?int, new_batch_name: ?string, caravans: list<string>, except: list<string>, rest: ?string, to_replacement: ?bool}
     */
    protected function dictatedBreedingStep(array $row, int $batchId): array
    {
        $tags = static fn (string $key): array => array_values(array_filter(array_map(static fn ($tag): string => trim((string) $tag), (array) ($row[$key] ?? []))));
        $name = trim((string) ($row['new_batch_name'] ?? ''));

        return [
            'batch_id' => $batchId,
            'answer' => $row['answer'] ?? null,
            'target_batch_id' => isset($row['target_batch_id']) ? (int) $row['target_batch_id'] : null,
            'new_batch_name' => $name !== '' ? $name : null,
            'caravans' => $tags('caravans'),
            'except' => $tags('except'),
            'rest' => $row['rest'] ?? null,
            'to_replacement' => isset($row['to_replacement']) ? (bool) $row['to_replacement'] : null,
        ];
    }
}

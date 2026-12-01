<?php

declare(strict_types=1);

namespace App\Http\Requests\Caravans;

use App\Application\DTOs\Caravans\TagCalvesByAiDTO;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Tags dictated to an AI client for untagged calves, each told by its mother's tag as the user said
 * it. `dry_run` checks without writing. The tag goes exactly as said.
 */
class TagCalvesByAiRequest extends FormRequest
{
    public const MAX_CALVES = 50;

    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, string> */
    public function rules(): array
    {
        return [
            'dry_run' => 'nullable|boolean',
            'tagged_at' => 'nullable|date_format:Y-m-d|before_or_equal:today',
            'items' => 'required|array|min:1|max:' . self::MAX_CALVES,
            'items.*.mother' => 'required|string|max:40',
            'items.*.tag' => 'required|string|max:100',
            'items.*.sex' => 'nullable|string|in:M,H',
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'tagged_at.before_or_equal' => 'La fecha de caravaneo no puede ser futura.',
            'items.max' => 'Se caravanean hasta ' . self::MAX_CALVES . ' crías por vez.',
            'items.*.tag.required' => 'Falta la caravana de la cría.',
        ];
    }

    public function toDto(int $companyId): TagCalvesByAiDTO
    {
        return new TagCalvesByAiDTO(
            companyId: $companyId,
            taggedAt: (string) ($this->validated('tagged_at') ?? date('Y-m-d')),
            dryRun: filter_var($this->validated('dry_run') ?? false, FILTER_VALIDATE_BOOLEAN),
            items: array_map(static fn (array $row): array => [
                'mother' => trim((string) $row['mother']),
                'tag' => trim((string) $row['tag']),
                'sex' => isset($row['sex']) && $row['sex'] !== '' ? (string) $row['sex'] : null,
            ], array_values((array) $this->validated('items')))
        );
    }
}

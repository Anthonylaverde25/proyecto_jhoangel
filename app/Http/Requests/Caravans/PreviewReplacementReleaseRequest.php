<?php

declare(strict_types=1);

namespace App\Http\Requests\Caravans;

use Illuminate\Foundation\Http\FormRequest;

class PreviewReplacementReleaseRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'moves'                         => 'required|array|min:1|max:2000',
            'moves.*.caravan_id'            => 'required|integer',
            'moves.*.target_batch_id'       => 'nullable|integer|required_without:moves.*.target_activity_id',
            'moves.*.target_activity_id'    => 'nullable|integer',
            'moves.*.target_batch_name'     => 'nullable|string|max:255',
            'moves.*.target_category_id'    => 'nullable|integer',
            'moves.*.target_subcategory_id' => 'nullable|integer',
        ];
    }

    /**
     * @return list<array{caravan_id: int, target_batch_id: ?int, target_activity_id: ?int, target_batch_name: ?string, target_category_id: ?int, target_subcategory_id: ?int}>
     */
    public function moves(): array
    {
        $int = fn ($value): ?int => $value === null || $value === '' ? null : (int) $value;

        return array_values(array_map(fn (array $move): array => [
            'caravan_id'            => (int) $move['caravan_id'],
            'target_batch_id'       => $int($move['target_batch_id'] ?? null),
            'target_activity_id'    => $int($move['target_activity_id'] ?? null),
            'target_batch_name'     => isset($move['target_batch_name']) ? (string) $move['target_batch_name'] : null,
            'target_category_id'    => $int($move['target_category_id'] ?? null),
            'target_subcategory_id' => $int($move['target_subcategory_id'] ?? null),
        ], $this->validated()['moves']));
    }
}

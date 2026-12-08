<?php

declare(strict_types=1);

namespace App\Http\Requests\Caravans;

use App\Application\DTOs\ChangeCaravanCategoryDTO;
use App\Core\Enums\CategoryChangeCause;
use App\Core\Enums\CategoryChangeSource;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * A manual category change. On the AI route the caravan comes from the path and is one; on the web
 * route the selection travels in caravan_ids. The cause is the person's: decision or correction.
 */
class ChangeCaravanCategoryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $single = $this->route('id') !== null;

        return [
            'caravan_ids' => $single ? ['prohibited'] : ['required', 'array', 'min:1', 'max:500'],
            'caravan_ids.*' => ['integer', 'distinct'],
            'category_id' => ['required', 'integer'],
            'subcategory_id' => ['nullable', 'integer'],
            'cause' => ['required', Rule::in([CategoryChangeCause::MANAGEMENT_DECISION->value, CategoryChangeCause::CORRECTION->value])],
            'occurred_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'notes' => ['nullable', 'string', 'max:500'],
            // The batch the animals move to in the same step, when theirs does not receive them.
            'target_batch_id' => ['nullable', 'integer', 'min:1'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'occurred_on.before_or_equal' => 'La fecha no puede ser futura.',
            'cause.in' => 'El motivo es «Decisión de manejo» o «Corrección de carga».',
        ];
    }

    public function toDto(int $companyId, CategoryChangeSource $source, ?int $caravanId = null): ChangeCaravanCategoryDTO
    {
        $notes = $this->validated('notes');

        return new ChangeCaravanCategoryDTO(
            companyId: $companyId,
            userId: $this->user()?->id !== null ? (int) $this->user()->id : null,
            caravanIds: $caravanId !== null
                ? [$caravanId]
                : array_map('intval', array_values((array) $this->validated('caravan_ids'))),
            categoryId: (int) $this->validated('category_id'),
            subcategoryId: $this->validated('subcategory_id') !== null ? (int) $this->validated('subcategory_id') : null,
            cause: CategoryChangeCause::from((string) $this->validated('cause')),
            occurredOn: (string) $this->validated('occurred_on'),
            notes: is_string($notes) && trim($notes) !== '' ? trim($notes) : null,
            source: $source,
            targetBatchId: $this->validated('target_batch_id') !== null ? (int) $this->validated('target_batch_id') : null
        );
    }
}

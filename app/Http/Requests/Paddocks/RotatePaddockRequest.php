<?php

declare(strict_types=1);

namespace App\Http\Requests\Paddocks;

use Illuminate\Foundation\Http\FormRequest;

/** The paddock the batches go to, which of them go (all when absent) and on which day. */
class RotatePaddockRequest extends FormRequest
{
    use ReadsMovePlaceReview;

    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'to_paddock_id' => ['required', 'integer'],
            'batch_ids' => ['nullable', 'array'],
            'batch_ids.*' => ['integer'],
            'date' => ['required', 'date_format:Y-m-d'],
            // AI channels: answers what the move would do and writes nothing (the review step).
            'dry_run' => ['sometimes', 'boolean'],
            // The bulls of a service order serving the batch stay where they are (P22).
            'bulls_stay' => ['sometimes', 'boolean'],
            ...$this->placeReviewRules(),
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'to_paddock_id.required' => 'Elegí el potrero de destino.',
            'date.required' => 'Indicá la fecha de la rotación.',
            'date.date_format' => 'La fecha tiene el formato AAAA-MM-DD.',
        ];
    }

    /** @return list<int>|null */
    public function batchIds(): ?array
    {
        $ids = $this->validated('batch_ids');

        return $ids === null ? null : array_values(array_map('intval', $ids));
    }

    public function dryRun(): bool
    {
        return $this->boolean('dry_run');
    }

    /** null: the bulls follow their served batches by default. */
    public function bullsGo(): ?bool
    {
        return $this->has('bulls_stay') ? !$this->boolean('bulls_stay') : null;
    }
}

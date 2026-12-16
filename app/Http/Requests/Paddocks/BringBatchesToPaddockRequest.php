<?php

declare(strict_types=1);

namespace App\Http\Requests\Paddocks;

use Illuminate\Foundation\Http\FormRequest;

/** The batches without a paddock that enter this one, together, and on which day. */
class BringBatchesToPaddockRequest extends FormRequest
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
            'batch_ids' => ['required', 'array', 'min:1'],
            'batch_ids.*' => ['integer'],
            'date' => ['required', 'date_format:Y-m-d'],
            // The bulls of a service order serving one of the batches stay where they are (P22).
            'bulls_stay' => ['sometimes', 'boolean'],
            ...$this->placeReviewRules(),
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'batch_ids.required' => 'Marcá al menos un lote para traer.',
            'batch_ids.min' => 'Marcá al menos un lote para traer.',
            'date.required' => 'Indicá la fecha de entrada.',
            'date.date_format' => 'La fecha tiene el formato AAAA-MM-DD.',
        ];
    }

    /** @return list<int> */
    public function batchIds(): array
    {
        return array_values(array_map('intval', $this->validated('batch_ids')));
    }

    /** null: the bulls follow their served batches by default. */
    public function bullsGo(): ?bool
    {
        return $this->has('bulls_stay') ? !$this->boolean('bulls_stay') : null;
    }
}

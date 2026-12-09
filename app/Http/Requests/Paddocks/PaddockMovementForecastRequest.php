<?php

declare(strict_types=1);

namespace App\Http\Requests\Paddocks;

use Illuminate\Foundation\Http\FormRequest;

/** The animals about to leave their batch and the batches about to receive them. */
class PaddockMovementForecastRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'caravan_ids' => ['nullable', 'array'],
            'caravan_ids.*' => ['integer'],
            'destination_batch_ids' => ['nullable', 'array'],
            'destination_batch_ids.*' => ['integer'],
        ];
    }

    /** @return list<int> */
    public function ids(string $key): array
    {
        return array_values(array_map('intval', $this->validated($key) ?? []));
    }
}

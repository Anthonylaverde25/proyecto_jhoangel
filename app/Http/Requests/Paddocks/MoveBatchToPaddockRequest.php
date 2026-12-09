<?php

declare(strict_types=1);

namespace App\Http\Requests\Paddocks;

use App\Core\Enums\PaddockStaySource;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Where a batch goes and on which day; no paddock takes it out of every paddock. */
class MoveBatchToPaddockRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'paddock_id' => ['nullable', 'integer'],
            'date' => ['required', 'date_format:Y-m-d'],
            // AI channels: answers what the move would do and writes nothing (the review step).
            'dry_run' => ['sometimes', 'boolean'],
            // BATCH_REFILLED: the paddock chosen for an empty batch that received animals (P7).
            'source' => ['nullable', Rule::in([PaddockStaySource::MANUAL->value, PaddockStaySource::BATCH_REFILLED->value])],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'date.required' => 'Indicá la fecha del movimiento.',
            'date.date_format' => 'La fecha tiene el formato AAAA-MM-DD.',
        ];
    }

    public function source(): PaddockStaySource
    {
        return PaddockStaySource::from((string) ($this->validated('source') ?? PaddockStaySource::MANUAL->value));
    }

    public function paddockId(): ?int
    {
        $id = $this->validated('paddock_id');

        return $id === null ? null : (int) $id;
    }

    public function dryRun(): bool
    {
        return $this->boolean('dry_run');
    }
}

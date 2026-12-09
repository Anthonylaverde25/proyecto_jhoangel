<?php

declare(strict_types=1);

namespace App\Http\Requests\Paddocks;

use Illuminate\Foundation\Http\FormRequest;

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

    public function paddockId(): ?int
    {
        $id = $this->validated('paddock_id');

        return $id === null ? null : (int) $id;
    }
}

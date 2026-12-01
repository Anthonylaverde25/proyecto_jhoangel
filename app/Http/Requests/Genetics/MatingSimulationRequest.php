<?php

declare(strict_types=1);

namespace App\Http\Requests\Genetics;

use Illuminate\Foundation\Http\FormRequest;

class MatingSimulationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        foreach (['bull_ids', 'female_ids'] as $field) {
            $val = $this->input($field);
            if (is_string($val) && trim($val) !== '') {
                $this->merge([$field => array_values(array_filter(explode(',', $val), static fn (string $v): bool => trim($v) !== ''))]);
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'bull_ids' => ['required', 'array', 'min:1', 'max:10'],
            'bull_ids.*' => ['required', 'integer', 'min:1', 'distinct'],
            'batch_id' => ['nullable', 'integer', 'min:1', 'required_without:female_ids', 'prohibits:female_ids'],
            'female_ids' => ['nullable', 'array', 'min:1', 'max:500', 'required_without:batch_id', 'prohibits:batch_id'],
            'female_ids.*' => ['required', 'integer', 'min:1', 'distinct'],
        ];
    }
}

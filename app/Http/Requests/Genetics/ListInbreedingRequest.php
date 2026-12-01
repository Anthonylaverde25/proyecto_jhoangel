<?php

declare(strict_types=1);

namespace App\Http\Requests\Genetics;

use App\Core\Enums\InbreedingRisk;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rules\Enum;

class ListInbreedingRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if ($this->has('in_herd_only')) {
            $raw = $this->input('in_herd_only');
            if ($raw === 'true' || $raw === 'TRUE') {
                $this->merge(['in_herd_only' => '1']);
            } elseif ($raw === 'false' || $raw === 'FALSE') {
                $this->merge(['in_herd_only' => '0']);
            }
        }

        if ($this->has('sex') && is_string($this->input('sex'))) {
            $this->merge(['sex' => strtoupper($this->input('sex'))]);
        }

        if ($this->has('risk') && is_string($this->input('risk'))) {
            $this->merge(['risk' => strtoupper($this->input('risk'))]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'batch_id' => ['nullable', 'integer', 'min:1'],
            'sex' => ['nullable', 'string', 'in:M,H'],
            'category_id' => ['nullable', 'integer', 'min:1'],
            'risk' => ['nullable', 'string', new Enum(InbreedingRisk::class)],
            'search' => ['nullable', 'string', 'max:100'],
            'in_herd_only' => ['nullable', 'boolean'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:200'],
        ];
    }
}

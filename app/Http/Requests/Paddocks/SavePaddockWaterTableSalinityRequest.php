<?php

declare(strict_types=1);

namespace App\Http\Requests\Paddocks;

use Illuminate\Foundation\Http\FormRequest;

/** A salinity sample of the water table: a correction sends it whole. The rules on the values are the domain's. */
class SavePaddockWaterTableSalinityRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'sampled_on' => ['required', 'date_format:Y-m-d'],
            'salinity_ds_m' => ['required', 'string', 'max:20'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'sampled_on.required' => 'Indicá qué día se sacó la muestra.',
            'sampled_on.date_format' => 'La fecha tiene el formato AAAA-MM-DD.',
            'salinity_ds_m.required' => 'Indicá la salinidad que dio la muestra.',
            'salinity_ds_m.string' => 'La salinidad tiene que ser un número, en dS/m: por ejemplo 1,8.',
            'salinity_ds_m.max' => 'La salinidad tiene que ser un número, en dS/m: por ejemplo 1,8.',
            'notes.max' => 'Las observaciones tienen hasta 2000 caracteres.',
        ];
    }
}

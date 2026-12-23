<?php

declare(strict_types=1);

namespace App\Http\Requests\Paddocks;

use Illuminate\Foundation\Http\FormRequest;

/** A reading of the water table: a correction sends it whole. The rules on the values are the domain's. */
class SavePaddockWaterTableReadingRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'measured_on' => ['required', 'date_format:Y-m-d'],
            'depth_m' => ['required', 'string', 'max:20'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'measured_on.required' => 'Indicá qué día se midió.',
            'measured_on.date_format' => 'La fecha tiene el formato AAAA-MM-DD.',
            'depth_m.required' => 'Indicá a cuántos metros está el agua.',
            'depth_m.string' => 'La profundidad tiene que ser un número, en metros: por ejemplo 2,35.',
            'depth_m.max' => 'La profundidad tiene que ser un número, en metros: por ejemplo 2,35.',
            'notes.max' => 'Las observaciones tienen hasta 2000 caracteres.',
        ];
    }
}

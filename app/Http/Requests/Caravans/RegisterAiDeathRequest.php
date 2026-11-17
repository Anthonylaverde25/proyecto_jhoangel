<?php

declare(strict_types=1);

namespace App\Http\Requests\Caravans;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Same date, cause and death batch rules as RegisterDeathRequest, for one caravan: the route names it.
 */
class RegisterAiDeathRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, string> */
    public function rules(): array
    {
        return [
            'death_date' => 'required|date_format:Y-m-d|before_or_equal:today',
            'death_cause_id' => 'required|integer',
            'observations' => 'nullable|string|max:500',
            'death_batch_id' => 'nullable|integer',
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'death_date.required' => 'Indicá la fecha de la muerte.',
            'death_date.before_or_equal' => 'La fecha de la muerte no puede ser futura.',
            'death_cause_id.required' => 'Elegí la causa de la muerte.',
        ];
    }
}

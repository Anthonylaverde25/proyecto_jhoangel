<?php

declare(strict_types=1);

namespace App\Http\Requests\Paternity;

use App\Core\Enums\SireIdentificationMethod;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rules\Enum;

class ConfirmPaternitiesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'confirmations' => 'required|array|min:1',
            'confirmations.*.calf_id' => 'required|integer',
            'confirmations.*.father_id' => 'nullable|integer|required_without:confirmations.*.semen_sire_id|prohibits:confirmations.*.semen_sire_id',
            'confirmations.*.semen_sire_id' => 'nullable|integer|required_without:confirmations.*.father_id|prohibits:confirmations.*.father_id',
            'confirmations.*.method' => ['required', 'string', new Enum(SireIdentificationMethod::class)],
            'confirmations.*.notes' => 'nullable|string|max:500',
        ];
    }

    public function messages(): array
    {
        return [
            'confirmations.*.father_id.required_without' => 'Elegí el padre.',
            'confirmations.*.semen_sire_id.required_without' => 'Elegí el padre.',
            'confirmations.*.father_id.prohibits' => 'Elegí un solo padre: caravana o padre de semen.',
            'confirmations.*.semen_sire_id.prohibits' => 'Elegí un solo padre: caravana o padre de semen.',
            'confirmations.*.method.required' => 'Elegí cómo se identificó el padre.',
        ];
    }
}

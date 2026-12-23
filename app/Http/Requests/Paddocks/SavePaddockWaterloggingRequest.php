<?php

declare(strict_types=1);

namespace App\Http\Requests\Paddocks;

use App\Core\Enums\WaterloggingExtent;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** A waterlogging as it stands: a correction sends it whole. The rules between fields are the domain's. */
class SavePaddockWaterloggingRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'extent' => ['required', Rule::enum(WaterloggingExtent::class)],
            'started_on' => ['required', 'date_format:Y-m-d'],
            // null = the paddock is still under water. Always sent, so a correction never reopens one by omission.
            'ended_on' => ['present', 'nullable', 'date_format:Y-m-d'],
            'area_ha' => ['nullable', 'string', 'max:20'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'extent.required' => 'Indicá si el agua tomó una parte o todo el potrero.',
            'extent.enum' => 'Indicá si el agua tomó una parte o todo el potrero.',
            'started_on.required' => 'Indicá desde qué día tiene agua.',
            'started_on.date_format' => 'La fecha tiene el formato AAAA-MM-DD.',
            'ended_on.present' => 'Indicá si el potrero sigue con agua.',
            'ended_on.date_format' => 'La fecha tiene el formato AAAA-MM-DD.',
            'area_ha.string' => 'Las hectáreas tienen que ser un número mayor que cero.',
            'area_ha.max' => 'Las hectáreas tienen que ser un número mayor que cero.',
            'notes.max' => 'Las observaciones tienen hasta 2000 caracteres.',
        ];
    }

    public function extent(): WaterloggingExtent
    {
        return WaterloggingExtent::from((string) $this->validated('extent'));
    }
}

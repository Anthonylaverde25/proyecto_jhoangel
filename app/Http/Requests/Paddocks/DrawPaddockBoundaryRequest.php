<?php

declare(strict_types=1);

namespace App\Http\Requests\Paddocks;

use Illuminate\Foundation\Http\FormRequest;

/** The outline as GeoJSON; its shape rules (points, crossings, area) belong to GeoPolygon. */
class DrawPaddockBoundaryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'geometry' => ['required', 'array'],
            'geometry.type' => ['required', 'string', 'in:Polygon'],
            'geometry.coordinates' => ['required', 'array'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'geometry.required' => 'Falta el contorno.',
            'geometry.type.in' => 'El contorno tiene que ser un polígono.',
        ];
    }

    /** @return array<string, mixed> */
    public function geometry(): array
    {
        return (array) $this->input('geometry');
    }
}

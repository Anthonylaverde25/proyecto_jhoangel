<?php

declare(strict_types=1);

namespace App\Http\Requests\Paddocks;

use App\Core\Enums\PaddockKind;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Name, code, hectares, kind and notes of a paddock (P10). Their format and uniqueness are domain
 * rules, so the screen gets them per field in Spanish.
 */
class StorePaddockRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:100'],
            'code' => ['nullable', 'string', 'max:32'],
            'area_ha' => ['nullable'],
            'rest_target_days' => ['nullable', 'integer'],
            'kind' => ['required', Rule::enum(PaddockKind::class)],
            'notes' => ['nullable', 'string', 'max:2000'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'name.required' => 'Indicá el nombre.',
            'name.max' => 'El nombre tiene hasta 100 caracteres.',
            'code.max' => 'El código tiene hasta 32 caracteres.',
            'rest_target_days.integer' => 'El descanso objetivo es un número entero de días.',
            'kind.required' => 'Indicá si es potrero o corral.',
            'kind.enum' => 'El tipo es potrero o corral.',
        ];
    }

    public function kind(): PaddockKind
    {
        return PaddockKind::from((string) $this->validated('kind'));
    }

    public function areaHa(): ?string
    {
        $area = $this->validated('area_ha');

        return $area === null ? null : (string) $area;
    }

    public function restTargetDays(): ?int
    {
        $days = $this->validated('rest_target_days');

        return $days === null ? null : (int) $days;
    }
}

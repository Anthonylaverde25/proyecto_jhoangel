<?php

declare(strict_types=1);

namespace App\Http\Requests\Forages;

use App\Core\Enums\ForageFamily;
use App\Core\Enums\ForageLifeCycle;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Name, scientific name, family and life cycle of a forage. */
class SaveForageRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:80'],
            'scientific_name' => ['nullable', 'string', 'max:120'],
            'family' => ['required', Rule::enum(ForageFamily::class)],
            'life_cycle' => ['required', Rule::enum(ForageLifeCycle::class)],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'name.required' => 'Indicá el nombre.',
            'name.max' => 'El nombre tiene hasta 80 caracteres.',
            'scientific_name.max' => 'El nombre científico tiene hasta 120 caracteres.',
            'family.required' => 'Indicá la familia.',
            'family.enum' => 'La familia es gramínea, leguminosa u otra.',
            'life_cycle.required' => 'Indicá si es anual o perenne.',
            'life_cycle.enum' => 'La duración es anual o perenne.',
        ];
    }

    public function family(): ForageFamily
    {
        return ForageFamily::from((string) $this->validated('family'));
    }

    public function lifeCycle(): ForageLifeCycle
    {
        return ForageLifeCycle::from((string) $this->validated('life_cycle'));
    }
}

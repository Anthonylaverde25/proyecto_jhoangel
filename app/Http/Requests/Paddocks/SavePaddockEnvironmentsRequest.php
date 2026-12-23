<?php

declare(strict_types=1);

namespace App\Http\Requests\Paddocks;

use App\Core\Enums\PaddockEnvironment;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** The kinds of land of a paddock, all of them at once. Repeated ones and hectares are the domain's rules. */
class SavePaddockEnvironmentsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            // Present but empty = the producer takes them all out.
            'environments' => ['present', 'array', 'max:20'],
            'environments.*.environment' => ['required', Rule::enum(PaddockEnvironment::class)],
            'environments.*.area_ha' => ['nullable', 'string', 'max:20'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'environments.present' => 'Indicá los ambientes del potrero.',
            'environments.*.environment.required' => 'Indicá el ambiente.',
            'environments.*.environment.enum' => 'Ese ambiente no es válido.',
            'environments.*.area_ha.string' => 'Las hectáreas tienen que ser un número mayor que cero.',
            'environments.*.area_ha.max' => 'Las hectáreas tienen que ser un número mayor que cero.',
        ];
    }

    /** @return list<array{environment: PaddockEnvironment, area_ha: ?string}> */
    public function environments(): array
    {
        return array_values(array_map(
            static fn (array $row): array => [
                'environment' => PaddockEnvironment::from((string) $row['environment']),
                'area_ha' => $row['area_ha'] ?? null,
            ],
            $this->validated('environments') ?? [],
        ));
    }
}

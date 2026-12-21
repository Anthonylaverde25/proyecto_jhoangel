<?php

declare(strict_types=1);

namespace App\Http\Requests\BirthOrders;

use Illuminate\Foundation\Http\FormRequest;

/** The calves to propose a breed for: the mother and, when known, the sire (bull or semen). */
class ProposeCalfBreedsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, string> */
    public function rules(): array
    {
        return [
            'birth_date' => 'nullable|date_format:Y-m-d',
            'rows' => 'required|array|min:1|max:500',
            'rows.*.mother_id' => 'required|integer|min:1',
            'rows.*.father_id' => 'nullable|integer|min:1',
            'rows.*.semen_sire_id' => 'nullable|integer|min:1',
        ];
    }

    /** @return list<array{mother_id: int, father_id: int|null, semen_sire_id: int|null}> */
    public function rows(): array
    {
        return array_values(array_map(static fn (array $row): array => [
            'mother_id' => (int) $row['mother_id'],
            'father_id' => isset($row['father_id']) ? (int) $row['father_id'] : null,
            'semen_sire_id' => isset($row['semen_sire_id']) ? (int) $row['semen_sire_id'] : null,
        ], $this->validated('rows')));
    }

    public function birthDate(): string
    {
        return (string) ($this->validated('birth_date') ?? (new \DateTimeImmutable('today'))->format('Y-m-d'));
    }
}

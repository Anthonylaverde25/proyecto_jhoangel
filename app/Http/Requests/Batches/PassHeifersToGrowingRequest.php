<?php

declare(strict_types=1);

namespace App\Http\Requests\Batches;

use App\Application\DTOs\Batches\PassHeifersToGrowingDTO;
use App\Core\Enums\HeiferDestination;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class PassHeifersToGrowingRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'caravan_ids' => 'required|array|min:1',
            'caravan_ids.*' => 'integer',
            'date' => 'required|date|before_or_equal:today',
            'target_batch_id' => 'nullable|integer|required_without:new_batch.name',
            'new_batch' => 'nullable|array',
            'new_batch.name' => 'nullable|string|max:100|required_without:target_batch_id',
            'new_batch.is_confined' => 'nullable|boolean|required_without:target_batch_id',
            'heifer_destination' => ['required', Rule::enum(HeiferDestination::class)],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'caravan_ids.required' => 'Elegí qué vaquillonas pasan.',
            'caravan_ids.min' => 'Elegí qué vaquillonas pasan.',
            'date.required' => 'Indicá la fecha en que pasan.',
            'date.before_or_equal' => 'La fecha no puede ser futura.',
            'target_batch_id.required_without' => 'Elegí a qué lote pasan.',
            'new_batch.name.required_without' => 'Poné el nombre del lote nuevo.',
            'new_batch.is_confined.required_without' => 'Elegí si el lote nuevo está en corral o a pastura.',
            'heifer_destination.required' => 'Elegí qué destino tienen ahora las vaquillonas.',
        ];
    }

    public function toDTO(int $batchId, int $companyId): PassHeifersToGrowingDTO
    {
        $data = $this->validated();

        return new PassHeifersToGrowingDTO(
            $companyId,
            $this->user()?->id,
            $batchId,
            array_map('intval', $data['caravan_ids']),
            (string) $data['date'],
            HeiferDestination::from((string) $data['heifer_destination']),
            isset($data['target_batch_id']) ? (int) $data['target_batch_id'] : null,
            isset($data['new_batch']['name']) ? trim((string) $data['new_batch']['name']) : null,
            isset($data['new_batch']['is_confined']) ? (bool) $data['new_batch']['is_confined'] : null,
        );
    }
}

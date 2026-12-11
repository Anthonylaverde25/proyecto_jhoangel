<?php

declare(strict_types=1);

namespace App\Http\Requests\WeighingOrders;

/**
 * The same weighing as a batch's, over every batch of a paddock: each average and each cage says
 * which batches it covers, several when one category of several batches went through together.
 */
class RegisterPaddockWeighingRequest extends RegisterBatchWeighingRequest
{
    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        $rules = parent::rules();
        unset($rules['batch_id']);

        return [
            ...$rules,
            'averages.*.batch_ids' => ['required', 'array', 'min:1', 'max:50'],
            'averages.*.batch_ids.*' => ['integer', 'min:1'],
            'groups.*.batch_ids' => ['required', 'array', 'min:1', 'max:50'],
            'groups.*.batch_ids.*' => ['integer', 'min:1'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            ...parent::messages(),
            'weighing_type.in' => 'Ese tipo de pesaje se toma animal por animal, no por potrero.',
            'averages.*.batch_ids.required' => 'Indicá de qué lote es cada fila.',
            'groups.*.batch_ids.required' => 'Indicá de qué lote es cada jaula.',
        ];
    }
}

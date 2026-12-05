<?php

declare(strict_types=1);

namespace App\Http\Requests\WeaningOrders;

use Illuminate\Foundation\Http\FormRequest;

/**
 * The same shape as an order, minus `issue` (it is born executed), with the weaning date required
 * and never in the future — it is the day the calves were weaned — and the chute data of each calf.
 */
final class RegisterWeaningRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $rules = (new EmitWeaningOrderRequest())->rules();
        unset($rules['issue']);

        return [
            ...$rules,
            'weaning_date' => 'required|date|before_or_equal:today',
            'completed_by_employee_id' => 'nullable|integer|min:1',
            'animals.*.weight' => 'nullable|numeric|gt:0|max:2000',
            // A calf without weight is declared not weighed: the weaning weight is never left out silently.
            'animals.*.not_weighed' => 'sometimes|boolean',
            // Every calf without a weight (listed or not) was not weighed: one declaration for the troop.
            'not_weighed_rest' => 'sometimes|boolean',
            // A problem with the weighing (a broken scale...), declared for the calves without weight.
            'weighing_incident' => 'sometimes|nullable|array',
            'weighing_incident.type' => 'required_with:weighing_incident|in:SCALE_BROKEN,NO_SCALE,ANIMAL_NOT_WEIGHABLE,OTHER',
            'weighing_incident.detail' => 'nullable|string|max:500',
            'animals.*.observations' => 'nullable|string|max:500',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            ...(new EmitWeaningOrderRequest())->messages(),
            'weaning_date.before_or_equal' => 'La fecha del destete no puede ser futura.',
            'animals.*.weight.gt' => 'El peso tiene que ser mayor a cero.',
            'animals.*.weight.max' => 'El peso no puede superar los 2000 kg.',
        ];
    }
}

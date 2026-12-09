<?php

declare(strict_types=1);

namespace App\Http\Requests\Batches;

use Illuminate\Foundation\Http\FormRequest;

class StartBatchServiceRequest extends FormRequest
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
            'service_method'                => 'sometimes|string|in:NATURAL,AI',
            'male_caravan_ids'              => 'required_unless:service_method,AI|array',
            'male_caravan_ids.*'            => 'required|integer|exists:caravans,id',
            'selected_female_caravan_ids'   => 'nullable|array|min:1',
            'selected_female_caravan_ids.*' => 'required|integer|exists:caravans,id',
            'target_bull_ratio'             => 'nullable|numeric|min:0.1|max:50',
            'planned_start_date'            => 'required|date',
            'planned_end_date'              => 'nullable|date|after_or_equal:planned_start_date',
            'service_type'                  => 'sometimes|string|in:single,multi,rotation',
            'is_controlled_service'         => 'sometimes|boolean',
            'female_sire_assignments'       => 'nullable|array',
            'female_sire_assignments.*.female_caravan_id'        => 'required_with:female_sire_assignments|integer|exists:caravans,id',
            'female_sire_assignments.*.assigned_male_caravan_id' => 'required_with:female_sire_assignments|integer|exists:caravans,id',
            'observations'                  => 'nullable|string|max:1000',
            'employee_id'                   => ['nullable', 'integer', 'min:1'],
            'accept_not_rested' => 'sometimes|boolean',
            // Potreros (Fase 2): other batches sharing the bulls' place, and where the bulls go.
            'served_batch_ids'              => 'nullable|array',
            'served_batch_ids.*'            => 'integer|min:1',
            'paddock_id'                    => 'nullable|integer|min:1',
            'unregistered_place'            => 'sometimes|boolean',
            // The answer to each group of the place review (P12): set aside, accept, move or include.
            'place_decisions'                          => 'nullable|array',
            'place_decisions.*.group'                  => 'required|string|max:40',
            'place_decisions.*.action'                 => 'required|string|in:SET_ASIDE,ACCEPT,MOVE,INCLUDE,CHANGE_PLACE',
            'place_decisions.*.destination_batch_id'   => 'nullable|integer|min:1',
            'place_decisions.*.destination_paddock_id' => 'nullable|integer|min:1',
            'place_decisions.*.reason'                 => 'nullable|string|max:255',
            'planned_semen'                 => 'nullable|array',
            'planned_semen.*.female_caravan_id' => 'required_with:planned_semen|integer',
            'planned_semen.*.item_id'       => 'nullable|integer',
        ];
    }
}

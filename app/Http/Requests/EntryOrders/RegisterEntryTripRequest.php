<?php

declare(strict_types=1);

namespace App\Http\Requests\EntryOrders;

use Illuminate\Foundation\Http\FormRequest;

/**
 * "Registrar viaje" on a purchase already on record: the DTE of the trip — new under `dte`, or one
 * already loaded by `dte_id` — the day the animals came off, a caravan per animal, and the head of
 * the DTE that did not come off with why. Where they go is the order's plan unless `destinations`
 * (from now on) or each animal's `batch_id` (this trip only) says otherwise.
 */
final class RegisterEntryTripRequest extends FormRequest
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
        // A new DTE's fields are required only when it comes.
        $dteRules = array_map(
            fn (string $rule) => str_replace('required|', 'required_with:dte|', $rule),
            LoadEntryOrderDteRequest::dteRules('dte.')
        );

        return [
            'dte_id' => 'nullable|required_without:dte|integer',
            'dte' => 'nullable|required_without:dte_id|array',
            ...$dteRules,
            'received_at' => 'required|date|before_or_equal:today',
            ...ReceiveEntryOrderRequest::animalRules(),
            'animals' => 'required|array|min:1|max:5000',
            'missing_head_count' => 'nullable|integer|min:0|max:5000',
            'reason' => 'nullable|string|max:1000',
            'tri_number' => 'nullable|string|max:40',
            ...StoreEntryOrderRequest::destinationRules(),
            'destination_reason' => 'nullable|string|max:255',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            ...LoadEntryOrderDteRequest::dteMessages('dte.'),
            ...ReceiveEntryOrderRequest::animalMessages(),
            'dte_id.required_without' => 'Indicá el DTE del viaje.',
            'dte.required_without' => 'Indicá el DTE del viaje.',
            'dte.dte_number.required_with' => 'Falta el número de DTE.',
            'dte.dte_date.required_with' => 'Falta la fecha del DTE.',
            'dte.head_count.required_with' => 'Faltan las cabezas que declara el DTE.',
            'received_at.required' => 'Falta la fecha de ingreso.',
            'received_at.before_or_equal' => 'La fecha de ingreso no puede ser futura.',
            'animals.required' => 'Cargá las caravanas de los animales que bajaron.',
            'animals.min' => 'Cargá las caravanas de los animales que bajaron.',
        ];
    }
}

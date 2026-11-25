<?php

declare(strict_types=1);

namespace App\Http\Requests\EntryOrders;

use Illuminate\Foundation\Http\FormRequest;

/**
 * "Registrar ingreso": the troop of an order plus its DTE under `dte` — the head it declares, the
 * day the animals entered and the animals received, one per caravan — and optionally the reason
 * to close it incomplete at once when fewer head arrived than were bought.
 */
final class RegisterEntryRequest extends FormRequest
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
        $rules = (new StoreEntryOrderRequest())->rules();
        unset($rules['confirm']);

        // The animals already arrived: the troop is always complete.
        $rules = array_map(
            fn (array|string $rule) => is_array($rule)
                ? array_map(fn ($part) => $part === StoreEntryOrderRequest::WHEN_CONFIRMED ? 'required' : $part, $rule)
                : $rule,
            $rules
        );
        // The transit batch's name is only needed when some animal has no destination: the domain says.
        $rules['batch_name'] = 'nullable|string|max:255';
        // The animals are weighed at the chute, one by one or by category: no estimated weight.
        $rules['estimated_weight'] = 'nullable|numeric|gt:0|max:2000';

        return [
            ...$rules,
            'dte' => 'required|array',
            ...LoadEntryOrderDteRequest::dteRules('dte.'),
            'dte.entered_at' => 'required|date|before_or_equal:today',
            ...ReceiveEntryOrderRequest::animalRules('dte.'),
            'dte.animals' => 'required|array|min:1|max:5000',
            // Head of the DTE that did not come off the truck: declared with why, never left in transit.
            'dte.missing_head_count' => 'nullable|integer|min:0|max:5000',
            'dte.missing_reason' => 'nullable|string|max:1000',
            'close_incomplete_reason' => 'nullable|string|max:1000',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            ...(new StoreEntryOrderRequest())->messages(),
            ...LoadEntryOrderDteRequest::dteMessages('dte.'),
            ...ReceiveEntryOrderRequest::animalMessages('dte.'),
            'dte.entered_at.required' => 'Falta la fecha de ingreso.',
            'dte.entered_at.before_or_equal' => 'La fecha de ingreso no puede ser futura.',
            'dte.animals.required' => 'Cargá las caravanas de los animales que ingresaron.',
            'dte.animals.min' => 'Cargá las caravanas de los animales que ingresaron.',
        ];
    }
}

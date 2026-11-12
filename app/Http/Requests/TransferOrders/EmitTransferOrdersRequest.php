<?php

declare(strict_types=1);

namespace App\Http\Requests\TransferOrders;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Several orders emitted together, one per destination activity. Each one has the shape of
 * EmitTransferOrderRequest.
 */
final class EmitTransferOrdersRequest extends FormRequest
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
        $rules = ['orders' => 'required|array|min:1|max:10'];

        foreach (EmitTransferOrderRequest::shapeRules() as $field => $rule) {
            $rules["orders.*.{$field}"] = $rule;
        }

        return $rules;
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'orders.required' => 'No hay órdenes para emitir.',
            'orders.*.destination_activity_id.required' => 'Declará la actividad de destino del movimiento.',
            'orders.*.animals.required' => 'Elegí al menos un animal.',
            'orders.*.animals.min' => 'Elegí al menos un animal.',
        ];
    }
}

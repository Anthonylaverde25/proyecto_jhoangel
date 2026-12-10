<?php

declare(strict_types=1);

namespace App\Http\Requests\WorkTemplates;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Shape only. Domain problems (unknown tags, unfit bull, pregnant females…) are reported
 * per row by ProcessLser01SubmissionUseCase, so the operator can repair them all at once.
 */
class ProcessLser01Request extends FormRequest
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
        return [
            // Potreros 2.8: the sheet is printed from a planned order and starts it.
            'service_order_id'    => 'required|integer',
            'start_date'          => 'required|date_format:Y-m-d',
            'paddock_id'          => 'nullable|integer',
            // The sheet's bull box, already split: blank slots are dropped by the DTO.
            'toros'               => 'required|array|min:1',
            'toros.*'             => 'nullable|string|max:100',
            'responsable'         => 'nullable|string|max:255',
            'observaciones'       => 'nullable|string',
            'rows'                => 'required|array|min:1',
            'rows.*.caravana'     => 'nullable|string|max:100',
            'rows.*.lote_id'      => 'nullable|integer',
            'rows.*.observations' => 'nullable|string',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'service_order_id.required'   => 'Falta la orden de servicio de la planilla.',
            'start_date.required'         => 'Falta la fecha de inicio de servicio.',
            'start_date.date_format'      => 'La fecha de inicio de servicio no es válida.',
            'toros.required'              => 'Faltan las caravanas de los toros que salieron.',
            'toros.min'                   => 'Faltan las caravanas de los toros que salieron.',
            'rows.required'               => 'La planilla no tiene vientres cargados.',
            'rows.min'                    => 'La planilla no tiene vientres cargados.',
        ];
    }
}

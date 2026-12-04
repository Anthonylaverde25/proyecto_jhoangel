<?php

declare(strict_types=1);

namespace App\Http\Requests\EntryOrders;

use App\Core\Interfaces\ICompanyContext;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * A reception: by hand on one DTE (`dte_id`, caravans received and caravans that will not arrive)
 * or at the chute (caravans read, by id or by number). Whether each caravan can be received is
 * decided by EntryOrderReceptionService, which reports every problem by row.
 */
final class ReceiveEntryOrderRequest extends FormRequest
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
            'method' => 'required|string|in:MANUAL,SHEET,manual,sheet',
            'received_at' => 'required|date',
            'dte_id' => 'nullable|required_without:receipt_sheet_id|integer',
            ...self::animalRules(),
            'missing_head_count' => 'nullable|integer|min:0|max:5000',
            // Manual reception: the head that arrived, confirmed against the DTE. Closes it.
            'received_head_count' => 'nullable|integer|min:0|max:5000',
            // The head counted that went to each batch, when they went to more than one.
            'heads_by_batch' => 'nullable|array|max:20',
            // Without batch_id: the transit batch, which the reception may create.
            'heads_by_batch.*.batch_id' => 'nullable|integer',
            // Where the animals go, decided at the reception: the order's distribution from now on.
            ...StoreEntryOrderRequest::destinationRules(),
            'heads_by_batch.*.head_count' => 'required|integer|min:0|max:5000',
            // The SENASA TRI its caravans were read from, if one was attached.
            'tri_number' => 'nullable|string|max:40',
            'reason' => 'nullable|string|max:1000',
            'destination_reason' => 'nullable|string|max:255',
            // By count, against a plan of several batches: what went elsewhere, as said at the chute.
            'declared_deviations' => 'nullable|array|max:60',
            'declared_deviations.*.planned_batch_id' => 'required|integer',
            // Without actual_batch_id: the transit batch.
            'declared_deviations.*.actual_batch_id' => 'nullable|integer',
            'declared_deviations.*.head_count' => 'required|integer|min:1|max:5000',
            'receipt_sheet_id' => 'nullable|required_if:method,SHEET,sheet|integer',
            'pages' => 'nullable|array|max:100',
            'pages.*' => 'integer|min:1',
            'completed_by_employee_id' => [
                'nullable',
                'integer',
                Rule::exists('employees', 'id')->where('company_id', app(ICompanyContext::class)->getCompanyId()),
            ],
        ];
    }

    /**
     * The animals that arrived, one per caravan written down. Breed and category come by position (a
     * code, or the manual reception's selector) or as written (`*_text`). Whether sex, category and
     * breed are needed is decided by EntryOrderReceptionService, which reports each missing cell by row.
     *
     * @return array<string, mixed>
     */
    public static function animalRules(string $prefix = ''): array
    {
        return [
            "{$prefix}animals" => 'present|array|max:5000',
            "{$prefix}animals.*.caravana" => 'present|nullable|string|max:30',
            "{$prefix}animals.*.sex" => 'nullable|string|max:1',
            // Distributed by animal at the chute: its own batch, or the transit batch.
            "{$prefix}animals.*.batch_id" => 'nullable|integer',
            "{$prefix}animals.*.to_transit" => 'nullable|boolean',
            "{$prefix}animals.*.breed_position" => 'nullable|integer|min:1|max:10',
            "{$prefix}animals.*.category_position" => 'nullable|integer|min:1|max:10',
            "{$prefix}animals.*.weight" => 'nullable|numeric|gt:0|max:2000',
            // The weight is the average of its category, not a weighing of the animal.
            "{$prefix}animals.*.weight_is_average" => 'nullable|boolean',
            "{$prefix}animals.*.body_condition" => 'nullable|numeric',
            // Written on an ING-03 printed with words: the server resolves them against the order.
            "{$prefix}animals.*.breed_text" => 'nullable|string|max:40',
            "{$prefix}animals.*.color_text" => 'nullable|string|max:40',
            "{$prefix}animals.*.category_text" => 'nullable|string|max:40',
            // What the chute saw on it as it came off the truck.
            "{$prefix}animals.*.arrival_findings" => 'nullable|array|max:3',
            "{$prefix}animals.*.arrival_findings.*" => 'string|in:EYE,EAR,LIMB',
        ];
    }

    /**
     * Messages for the received animals' fields, told on their row.
     *
     * @return array<string, string>
     */
    public static function animalMessages(string $prefix = ''): array
    {
        return [
            "{$prefix}animals.*.weight.numeric" => 'El peso tiene que ser un número.',
            "{$prefix}animals.*.weight.gt" => 'El peso tiene que ser mayor a cero.',
            "{$prefix}animals.*.weight.max" => 'El peso no puede superar los 2000 kg.',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            ...self::animalMessages(),
            'method.in' => 'La recepción es manual (MANUAL) o desde una planilla ING-03 (SHEET).',
            'dte_id.required_without' => 'Indicá el DTE que se recibe.',
            'received_at.required' => 'Falta la fecha de recepción.',
            'animals.*.arrival_findings.*.in' => 'Las lesiones al arribo son ojo (EYE), oreja (EAR) o aplomo (LIMB).',
        ];
    }
}

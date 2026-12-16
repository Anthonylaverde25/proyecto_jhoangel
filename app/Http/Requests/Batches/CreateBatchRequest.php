<?php

declare(strict_types=1);

namespace App\Http\Requests\Batches;

use App\Http\Requests\Concerns\ValidatesBatchClassification;
use Illuminate\Contracts\Validation\Validator;
use App\Http\Requests\ServiceOrders\PlaceDecisionRules;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class CreateBatchRequest extends FormRequest
{
    use ValidatesBatchClassification;

    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $companyId = (int) $this->header('X-Company-ID');

        return [
            'name'          => 'required|string|max:255',
            'farm_id'       => 'nullable|integer|exists:farms,id',
            'activity_id'   => 'nullable|integer|exists:activities,id',
            'weight'        => 'nullable|numeric|min:0',
            'min_weight'    => 'nullable|numeric|min:0',
            'max_weight'    => 'nullable|numeric|min:0|gte:min_weight',
            // Optional: where the new batch is (P23); without a date, today.
            'paddock_id'    => 'nullable|integer',
            'paddock_date'  => 'nullable|date_format:Y-m-d',
            // Several services in that paddock (a juntada): the one the batch joins.
            'join_order_id' => 'nullable|integer',
            // The paddock has bulls: whether the new batch enters that service (group «batch:new»).
            ...PlaceDecisionRules::rules(),
            'knows_to_eat'  => 'nullable|boolean',
            'is_confined'   => 'nullable|boolean',
            'age_in_months' => 'nullable|integer|min:0',
            'observaciones' => 'nullable|string',
            'batch_type_id' => [
                'required',
                'integer',
                Rule::exists('company_batch_type', 'batch_type_id')
                    ->where('company_id', $companyId)
                    ->where('is_enabled', true),
            ],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $this->validateBatchClassification(
                $validator,
                $this->input('activity_id'),
                $this->input('batch_type_id'),
                $this->has('is_confined')
            );
        });
    }
}
